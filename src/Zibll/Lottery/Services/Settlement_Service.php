<?php
/**
 * Transactional settlement of one admitted draw request.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use Sakura\ImageOptimizer\Zibll\Lottery\Support\User_Exception;
use Throwable;
use WP_Error;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Daily;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Board;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Events;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Prizes;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Requests;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Budget_Busy_Exception;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Cards;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db_Errors;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Theme_Assets;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Transaction;

/**
 * Ports the second transaction of the legacy draw flow.
 *
 * The caller must have already registered the admitted request (Draw_Service).
 * settle() opens its own transaction, serializes per-user draws with the same
 * draw_lock row, and follows: daily counters, ledger snapshot, stock consume,
 * charge, usage increment, award, budget reserve, budget spend, ledger event,
 * RNG proof, request settle, commit. User assets are always locked before the
 * shared budget row so concurrent draws cannot form a lock cycle.
 */
final class Settlement_Service {

	/**
	 * Maximum bytes of the theme order number.
	 */
	private const ORDER_NUM_MAX = 50;

	/**
	 * How long a request may stay admitted before the live prize status is re-checked.
	 */
	private const STALE_REQUEST_SECONDS = 120;

	/**
	 * Dependencies.
	 *
	 * @var array<string,object>
	 */
	private array $deps;

	/**
	 * Store dependencies.
	 *
	 * @param Transaction     $tx      Transactions.
	 * @param Requests        $requests Requests repository.
	 * @param Prizes          $prizes   Prizes repository.
	 * @param Daily           $daily    Daily counters.
	 * @param Events          $events   Request events.
	 * @param Budget_Service  $budget   Budget service.
	 * @param Grant_Service   $grants   Grant service.
	 * @param Theme_Assets    $assets   Theme assets.
	 * @param Prize_Picker    $picker   Prize picker.
	 * @param Rng_Service     $rng      Randomness.
	 * @param Settings        $settings Settings.
	 * @param Clock           $clock    Clock.
	 * @param Audit_Service   $audit    Audit.
	 */
	public function __construct(
		Transaction $tx,
		Requests $requests,
		Prizes $prizes,
		Daily $daily,
		Events $events,
		Budget_Service $budget,
		Grant_Service $grants,
		Theme_Assets $assets,
		Prize_Picker $picker,
		Rng_Service $rng,
		Settings $settings,
		Clock $clock,
		Audit_Service $audit,
		?Board $board = null,
		?Board_Simulator $simulator = null
	) {
		$this->deps = array(
			'tx'       => $tx,
			'board'    => $board,
			'sim'      => $simulator,
			'requests' => $requests,
			'prizes'   => $prizes,
			'daily'    => $daily,
			'events'   => $events,
			'budget'   => $budget,
			'grants'   => $grants,
			'assets'   => $assets,
			'picker'   => $picker,
			'rng'      => $rng,
			'settings' => $settings,
			'clock'    => $clock,
			'audit'    => $audit,
		);
	}

	/**
	 * Settle one admitted request in a fresh transaction.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $uuid       Request UUID.
	 * @param int    $user_id    User ID.
	 * @param string $game       Game key.
	 * @param object $snapshot   Active probability snapshot.
	 * @return array<string,mixed>|WP_Error
	 */
	public function settle( int $request_id, string $uuid, int $user_id, string $game, object $snapshot ) {
		global $wpdb;
		if ( isset( $wpdb->last_error ) ) {
			$wpdb->last_error = '';
		}

		if ( ! $this->innodb_ready() ) {
			return new WP_Error( 'maintenance', __( '抽奖数据表引擎不是 InnoDB，已暂停结算，请联系管理员。', 'sakura-imgopt' ) );
		}

		$tx       = $this->deps['tx'];
		$clock    = $this->deps['clock'];
		$requests = $this->deps['requests'];
		$now      = $clock->now();
		$today    = $clock->today();

		// The settled row travels back with the result so the REST controller does
		// not have to SELECT the same request again after settlement rewrote it.
		$settled_row = (object) array();

		if ( ! $tx->begin() ) {
			return new WP_Error( 'draw_failed', __( '无法启动抽奖事务。', 'sakura-imgopt' ) );
		}

		try {
			if ( ! $requests->lock_user_draw( $user_id, $now ) ) {
				throw new User_Exception( __( '无法锁定用户抽奖状态。', 'sakura-imgopt' ) );
			}

			$request = $requests->find_by_id_for_update( $request_id );
			if ( ! $request || (int) $request->user_id !== $user_id || (string) $request->game !== $game ) {
				throw new User_Exception( __( '抽奖请求凭证不存在或不匹配。', 'sakura-imgopt' ) );
			}
			if ( 'admitted' !== (string) $request->request_status || 'processing' !== (string) $request->award_status ) {
				$tx->commit();

				return $this->replay_result( $request );
			}

			$rng = $this->rng_material( $request, $snapshot );
			if ( is_wp_error( $rng ) ) {
				throw new User_Exception( $rng->get_error_message() );
			}

			$win_limit = max( 0, (int) $this->deps['settings']->int( 'lottery_user_win_limit' ) );
			if ( $win_limit > 0 ) {
				$from = $today . ' 00:00:00';
				$to   = gmdate( 'Y-m-d', strtotime( $from . ' +1 day' ) ) . ' 00:00:00';
				if ( $requests->count_wins_between( $user_id, $from, $to ) >= $win_limit ) {
					throw new User_Exception( __( '你今日中奖次数已达到上限，请明天再来！', 'sakura-imgopt' ) );
				}
			}

			$assets_probe = $this->deps['assets'];
			if ( method_exists( $assets_probe, 'available' ) && ! $assets_probe->available() ) {
				throw new User_Exception( __( '子比资产服务暂不可用。', 'sakura-imgopt' ) );
			}

			$daily = $this->deps['daily']->lock( $user_id, $today, $game );
			if ( ! $daily ) {
				throw new User_Exception( __( '无法锁定每日次数。', 'sakura-imgopt' ) );
			}

			$assets      = $this->deps['assets'];
			$before      = array( 'points' => $assets->points( $user_id ), 'balance' => $assets->balance( $user_id ) );
			$free_max    = max( 0, (int) $this->deps['settings']->int( 'lottery_daily_free_times' ) );
			$use_free    = (int) $daily->free_used < $free_max;
			$charge      = $use_free ? array( 'type' => 'none', 'amount' => 0.0 ) : $this->cost( $game );

			if ( 'dice' === $game ) {
				$dice_result = $this->settle_dice( $request, $request_id, $uuid, $user_id, $snapshot, $daily, $use_free, $charge, $before, $now, $today, $rng );
				if ( ! $tx->commit() ) {
					throw new User_Exception( __( '无法提交骰子结算。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller converts it to a WP_Error.
				}

				$assets->invalidate( $user_id );
				$this->deps['audit']->record( 'draw', 'success', __( '骰子抽奖成功', 'sakura-imgopt' ), array( 'game' => 'dice', 'dice' => $dice_result['board']['dice'] ?? 0, 'cost_type' => $charge['type'], 'cost_amount' => (float) $charge['amount'] ), $uuid, $user_id );

				return $dice_result;
			}

			$items = $this->enrich_items( $snapshot, $game );
			$item_ids = array();
			foreach ( $items as $item ) {
				$item_ids[] = (int) ( $item['pool_item_id'] ?? 0 );
			}
			$won = $requests->won_counts( $user_id, $item_ids );

			$prize = $this->deps['picker']->pick( $items, $won, (string) $rng['seed'], (string) $rng['context'] );
			if ( is_wp_error( $prize ) ) {
				throw new User_Exception( $prize->get_error_message() );
			}
			if ( ! $prize ) {
				throw new User_Exception( __( '奖品选择器未返回有效结果。', 'sakura-imgopt' ) );
			}

			$catalog_id = (int) ( $prize->prize_catalog_id ?? 0 );
			$bucket_id  = (int) ( $prize->inventory_bucket_id ?? 0 );
			$pool_id    = (int) ( $prize->pool_id ?? 0 );
			$pool_item  = (int) ( $prize->pool_item_id ?? 0 );
			if ( $catalog_id < 1 || $bucket_id < 1 || $pool_item < 1 ) {
				throw new User_Exception( __( '奖品映射不完整，本次不扣费也不计次数。', 'sakura-imgopt' ) );
			}
			if ( $this->is_stale_request( $request, $now ) && ! $this->deps['prizes']->is_active_item( $pool_item, $catalog_id ) ) {
				throw new User_Exception( __( '奖品已下架，本次不扣费也不计次数。', 'sakura-imgopt' ) );
			}

			$bucket = $this->deps['prizes']->lock_bucket( $bucket_id, $catalog_id );
			if ( ! $bucket ) {
				throw new User_Exception( __( '奖池库存不存在，本次不扣费也不计次数。', 'sakura-imgopt' ) );
			}
			if ( (int) $bucket->stock_remaining >= 0 ) {
				if ( 0 === (int) $bucket->stock_remaining ) {
					throw new User_Exception( __( '奖品库存刚刚发生变化，本次不扣费也不计次数，请重新发起。', 'sakura-imgopt' ) );
				}
				if ( ! $this->deps['prizes']->consume_bucket( $bucket_id, $catalog_id ) ) {
					throw new User_Exception( __( '奖品库存刚刚发生变化，本次不扣费也不计次数，请重新发起。', 'sakura-imgopt' ) );
				}
			}

			$reward_type   = in_array( (string) $prize->prize_type, array( 'points', 'balance' ), true ) ? (string) $prize->prize_type : 'none';
			$reward_amount = 'none' === $reward_type ? 0.0 : (float) $prize->prize_value;
			if ( $reward_amount > 0 && $this->deps['budget']->limit( $reward_type ) <= 0 ) {
				throw new User_Exception( __( '本期奖励预算已用尽，本次不扣费也不计次数。', 'sakura-imgopt' ) );
			}

			$cost_state = 'none';
			$after_cost = $before;
			if ( $charge['amount'] > 0 && 'none' !== $charge['type'] ) {
				if ( ! $assets->update( $user_id, (string) $charge['type'], - (float) $charge['amount'], $this->order_num( $uuid, 'cost' ), __( '抽奖消耗', 'sakura-imgopt' ), $game ) ) {
					throw new User_Exception( __( '资产不足或扣除失败。', 'sakura-imgopt' ) );
				}
				$cost_state = 'deducted';
				$after_cost = array(
					'points'  => (int) $assets->points( $user_id ),
					'balance' => (float) $assets->balance( $user_id ),
				);
			}

			if ( ! $this->deps['daily']->increment( (int) $daily->id, $use_free ) ) {
				throw new User_Exception( __( '无法更新每日抽奖次数。', 'sakura-imgopt' ) );
			}

			$award = $this->award( $user_id, $prize, $uuid, $request_id, $now );
			if ( is_wp_error( $award ) ) {
				throw new User_Exception( $award->get_error_message() );
			}

			// Lock order: user assets first, budget row last. Every draw that
			// touches both follows this order, so two draws on the same
			// budget row cannot form a usermeta/budget cycle.
			$budget_parts = $this->deps['budget']->reserve( (int) ( $snapshot->campaign_id ?? 0 ), $reward_type, $reward_amount, $today );
			if ( false === $budget_parts ) {
				throw new User_Exception( __( '本期奖励预算已用尽，本次不扣费也不计次数。', 'sakura-imgopt' ) );
			}

			if ( ! $this->deps['budget']->spend( (int) ( $snapshot->campaign_id ?? 0 ), $reward_type, $reward_amount, $today, $budget_parts ) ) {
				throw new User_Exception( __( '无法核销奖励预算。', 'sakura-imgopt' ) );
			}

			$after = array( 'points' => $assets->points( $user_id ), 'balance' => $assets->balance( $user_id ) );
			if ( ! $this->deps['events']->add(
				$request_id,
				'asset_ledger',
				'success',
				array(
					'game'           => $game,
					'cost_type'      => $charge['type'],
					'cost_amount'    => (float) $charge['amount'],
					'cost_status'    => $cost_state,
					'prize_type'     => $reward_type,
					'prize_value'    => $reward_amount,
					'award_status'   => $award['status'],
					'points_before'  => $before['points'],
					'points_after'   => $after['points'],
					'balance_before' => $before['balance'],
					'balance_after'  => $after['balance'],
				)
			) ) {
				throw new User_Exception( __( '无法写入资金变动台账。', 'sakura-imgopt' ) );
			}

			$proof = $this->deps['rng']->proof( (string) $rng['context'], 1, (int) $prize->_zse_rng_total, 'pool' );
			$proof['eligible_items']        = $prize->_zse_eligible_items;
			$proof['eligible_hash']         = $prize->_zse_eligible_hash;
			$proof['selected_pool_item_id'] = $pool_item;
			$proof['selected_range_start']  = $prize->_zse_rng_range_start;
			$proof['selected_range_end']    = $prize->_zse_rng_range_end;
			if ( true !== $this->deps['rng']->verify( $proof ) ) {
				throw new User_Exception( __( '抽奖随机证明自校验失败。', 'sakura-imgopt' ) );
			}
			if ( (int) $proof['roll'] !== (int) $prize->_zse_rng_roll ) {
				throw new User_Exception( __( '抽奖随机证明与结果不一致。', 'sakura-imgopt' ) );
			}

			$result_json = array(
				'snapshot_hash'    => (string) ( $snapshot->snapshot_hash ?? '' ),
				'rng_proof'        => $proof,
				'rng_verified'     => true,
				'rng_method'       => (string) ( $snapshot->algorithm_version ?? 'crypto_v1' ),
				'rng_roll'         => (int) $prize->_zse_rng_roll,
				'rng_total'        => (int) $prize->_zse_rng_total,
				'pool_id'          => $pool_id,
				'pool_item_id'     => $pool_item,
				'prize_catalog_id' => $catalog_id,
			);

			$fields  = array(
				'prize_id'           => $catalog_id,
				'pool_id'            => $pool_id,
				'pool_item_id'       => $pool_item,
				'prize_catalog_id'   => $catalog_id,
				'prize_name'         => (string) $prize->name,
				'prize_type'         => (string) $prize->prize_type,
				'prize_value'        => (float) $prize->prize_value,
				'prize_payload'      => empty( $award['payload'] ) ? '' : (string) ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $award['payload'] ) : json_encode( $award['payload'] ) ),
				'cost_type'          => $charge['type'],
				'cost_amount'        => (float) $charge['amount'],
				'cost_status'        => $cost_state,
				'award_status'       => $award['status'],
				'request_status'     => 'settled',
				'fulfillment_status' => in_array( $award['status'], array( 'pending_claim', 'manual_pending' ), true ) ? 'pending' : 'delivered',
				'rng_nonce'          => (string) $rng['commitment'],
				'rng_commit'         => (string) $rng['commitment'],
				'rng_proof'          => (string) ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $proof, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $proof ) ),
				'result_json'        => (string) ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $result_json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $result_json ) ),
				'asset_points'       => $after['points'],
				'asset_balance'      => $after['balance'],
				'settled_at'         => $now,
				'updated_at'         => $now,
			);
			$updated = $requests->update( $request_id, $fields );
			if ( ! $updated ) {
				throw new User_Exception( __( '无法保存抽奖结果。', 'sakura-imgopt' ) );
			}
			$settled_row = (object) array_merge( (array) $request, $fields );
			if ( ! $this->deps['events']->add( $request_id, 'settled', 'success', $result_json ) ) {
				throw new User_Exception( __( '无法写入结算事件。', 'sakura-imgopt' ) );
			}

			if ( ! $tx->commit() ) {
				throw new User_Exception( __( '无法提交抽奖结算。', 'sakura-imgopt' ) );
			}
		} catch ( Throwable $exception ) {
			// Capture the SQL error before rollback/audit queries clear
			// $wpdb->last_error; otherwise a retryable 1020 looks like a
			// business failure ("资产不足").
			$db_error = $this->db_error_message();
			$tx->rollback();
			$this->deps['audit']->record( 'draw', 'failed', $exception->getMessage(), array( 'game' => $game ), $uuid, $user_id );

			$retryable = Db_Errors::is_retryable( '' !== $db_error ? $db_error : $exception->getMessage() );
			$safe      = $exception instanceof User_Exception ? $exception->getMessage() : __( '抽奖结算失败，请稍后再试。', 'sakura-imgopt' );

			if ( $exception instanceof Budget_Busy_Exception ) {
				return new WP_Error(
					'draw_budget_busy',
					$exception->getMessage(),
					array(
						'status'         => 429,
						'retryable'      => true,
						'retry_after_ms' => $exception->retry_after_ms(),
					)
				);
			}

			return new WP_Error(
				'draw_failed',
				$safe,
				array(
					'retryable' => $retryable,
					'status'    => $retryable ? 503 : 409,
				)
			);
		}

		$assets->invalidate( $user_id );
		$this->deps['audit']->record(
			'draw',
			'success',
			__( '抽奖成功', 'sakura-imgopt' ),
			array(
				'game'        => $game,
				'prize_id'    => $catalog_id,
				'snapshot_id' => (int) ( $snapshot->id ?? 0 ),
				'cost_type'   => $charge['type'],
				'cost_amount' => (float) $charge['amount'],
			),
			$uuid,
			$user_id
		);

		return array(
			'replayed'   => false,
			'settlement' => 'settled',
			'request_id' => $request_id,
			'request'    => $settled_row,
			'prize'      => $prize,
			'award'      => $award,
			'cost'       => $charge,
			'assets_at_cost' => $after_cost,
		);
	}

	/**
	 * Settle one dice roll inside the caller's transaction.
	 *
	 * @param object $request    Locked request row (returned settled for the REST reply).
	 * @param int    $request_id Request ID.
	 * @param string $uuid       Request UUID.
	 * @param int    $user_id    User ID.
	 * @param object $snapshot   Active snapshot (campaign source).
	 * @param object $daily      Locked daily row.
	 * @param bool   $use_free   Free draw this time.
	 * @param array{type:string,amount:float} $charge Cost.
	 * @param array{points:float,balance:float} $before Balances before.
	 * @param string $now        Now.
	 * @param string $today      Current period key.
	 * @param array{seed:string,commitment:string,context:string} $rng RNG material.
	 * @return array<string,mixed>
	 * @throws User_Exception On any unrecoverable step.
	 */
	private function settle_dice( object $request, int $request_id, string $uuid, int $user_id, object $snapshot, object $daily, bool $use_free, array $charge, array $before, string $now, string $today, array $rng ): array {
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are converted to WP_Error by the caller.
		$board_repo = $this->deps['board'];
		$sim        = $this->deps['sim'];
		if ( ! $board_repo instanceof Board || ! $sim instanceof Board_Simulator ) {
			throw new User_Exception( __( '棋盘服务未装配。', 'sakura-imgopt' ) );
		}

		$campaign_id = (int) ( $snapshot->campaign_id ?? 0 );
		$admission   = json_decode( (string) ( $request->result_json ?? '' ), true );
		$frozen      = is_array( $admission ) && isset( $admission['board_snapshot'] ) && is_array( $admission['board_snapshot'] )
			? $admission['board_snapshot']
			: array();

		$tiles = array();
		$rules = array();
		if ( ! empty( $frozen['id'] ) ) {
			// The board was copied into the admitted request. Use that copy even
			// if the admin has edited or deleted the live board since.
			$board = (object) array(
				'id'            => (int) $frozen['id'],
				'snapshot_hash' => (string) ( $frozen['snapshot_hash'] ?? '' ),
				'tile_count'    => (int) ( $frozen['tile_count'] ?? 0 ),
			);
			$rules = isset( $frozen['rules'] ) && is_array( $frozen['rules'] ) ? $frozen['rules'] : array();
			foreach ( (array) ( $frozen['tiles'] ?? array() ) as $index => $tile ) {
				if ( ! is_array( $tile ) ) {
					throw new User_Exception( __( '骰子棋盘快照损坏，请重新发起。', 'sakura-imgopt' ) );
				}
				$tiles[ (int) $index ] = array(
					'name'          => (string) ( $tile['name'] ?? '' ),
					'effect_type'   => (string) ( $tile['effect_type'] ?? '' ),
					'effect_params' => isset( $tile['effect_params'] ) && is_array( $tile['effect_params'] ) ? $tile['effect_params'] : array(),
				);
			}
		} else {
			$board = $board_repo->current( $campaign_id, Board_Service::BOARD_KEY );
			if ( ! $board ) {
				throw new User_Exception( __( '骰子棋盘尚未配置。', 'sakura-imgopt' ) );
			}
			foreach ( $board_repo->tiles( (int) $board->id ) as $row ) {
				$params                          = json_decode( (string) ( $row->effect_params ?? '{}' ), true );
				$tiles[ (int) $row->tile_index ] = array(
					'name'          => (string) $row->name,
					'effect_type'   => (string) $row->effect_type,
					'effect_params' => is_array( $params ) ? $params : array(),
				);
			}
			$rules = json_decode( (string) ( $board->rules_json ?? '{}' ), true );
			$rules = is_array( $rules ) ? $rules : array();
		}

		$tile_count = count( $tiles );
		if ( $tile_count < Board_Simulator::MIN_TILES || $tile_count !== (int) $board->tile_count ) {
			throw new User_Exception( __( '骰子棋盘格子数量不一致，请重新发起或联系管理员。', 'sakura-imgopt' ) );
		}
		for ( $index = 0; $index < $tile_count; $index++ ) {
			if ( ! isset( $tiles[ $index ] ) ) {
				throw new User_Exception( __( '骰子棋盘格子索引不连续，请重新发起或联系管理员。', 'sakura-imgopt' ) );
			}
		}
		if ( ! hash_equals( (string) $board->snapshot_hash, $sim->snapshot_hash( $tiles, $rules ) ) ) {
			throw new User_Exception( __( '骰子棋盘快照校验失败，请重新发起。', 'sakura-imgopt' ) );
		}

		$state = $board_repo->state( $user_id, true );
		if ( (int) $state['board_id'] !== (int) $board->id ) {
			$state = array( 'board_id' => (int) $board->id, 'position' => 0, 'laps' => 0 );
		}
		$position = $sim->normalize_position( (int) $state['position'], $tile_count );
		$max_laps = max( 0, (int) ( $rules['max_laps'] ?? 0 ) );
		if ( $max_laps > 0 && (int) $state['laps'] >= $max_laps ) {
			/* translators: %d: maximum number of laps. */
			throw new User_Exception( sprintf( __( '已完成最多 %d 次轮回，不能继续投掷。', 'sakura-imgopt' ), $max_laps ) );
		}

		$proof = $this->deps['rng']->proof( (string) $rng['context'], 1, 6, 'dice' );
		if ( true !== $this->deps['rng']->verify( $proof ) ) {
			throw new User_Exception( __( '骰子随机证明自校验失败。', 'sakura-imgopt' ) );
		}
		$dice = (int) $proof['roll'];

		$moved    = $sim->move( $position, $dice, $tile_count );
		$resolved = $sim->resolve_effects( (int) $moved['position'], $tiles, $tile_count );
		if ( is_wp_error( $resolved ) ) {
			throw new User_Exception( $resolved->get_error_message() );
		}

		$reward_type  = 'none';
		$reward_value = 0.0;
		$reward_name  = __( '谢谢参与', 'sakura-imgopt' );
		foreach ( $resolved['events'] as $event ) {
			$type = (string) ( $event['type'] ?? '' );
			if ( 'reward_points' === $type ) {
				$reward_type  = 'points';
				$reward_value = (float) ( $event['payload']['value'] ?? 0 );
				$reward_name  = (string) ( $event['tile_name'] ?? $reward_name );
				break;
			}
			if ( 'reward_balance' === $type ) {
				$reward_type  = 'balance';
				$reward_value = (float) ( $event['payload']['value'] ?? 0 );
				$reward_name  = (string) ( $event['tile_name'] ?? $reward_name );
				break;
			}
		}

		$laps = (int) $state['laps'] + (int) $moved['laps'] + (int) $resolved['laps'];
		if ( $max_laps > 0 ) {
			$laps = min( $laps, $max_laps );
		}
		$final = ! empty( $moved['reached_end'] ) ? 0 : (int) $resolved['final_position'];

		if ( $reward_value > 0 && $this->deps['budget']->limit( $reward_type ) <= 0 ) {
			throw new User_Exception( __( '本期奖励预算已用尽，本次不扣费也不计次数。', 'sakura-imgopt' ) );
		}

		$cost_state = 'none';
		$after_cost = $before;
		if ( $charge['amount'] > 0 && 'none' !== $charge['type'] ) {
			if ( ! $this->deps['assets']->update( $user_id, (string) $charge['type'], - (float) $charge['amount'], $this->order_num( $uuid, 'cost' ), __( '抽奖消耗', 'sakura-imgopt' ), 'dice' ) ) {
				throw new User_Exception( __( '资产不足或扣除失败。', 'sakura-imgopt' ) );
			}
			$cost_state = 'deducted';
			$after_cost = array(
				'points'  => (int) $this->deps['assets']->points( $user_id ),
				'balance' => (float) $this->deps['assets']->balance( $user_id ),
			);
		}

		if ( ! $this->deps['daily']->increment( (int) $daily->id, $use_free ) ) {
			throw new User_Exception( __( '无法更新每日抽奖次数。', 'sakura-imgopt' ) );
		}

		if ( in_array( $reward_type, array( 'points', 'balance' ), true ) && $reward_value > 0 ) {
			if ( ! $this->deps['assets']->update( $user_id, $reward_type, $reward_value, $this->order_num( $uuid, 'award' ), __( '抽奖奖励', 'sakura-imgopt' ), $reward_name ) ) {
				throw new User_Exception( __( '奖品发放失败，扣除已回滚。', 'sakura-imgopt' ) );
			}
		}

		// Same user-assets-before-budget order as the pool path.
		$budget_parts = $this->deps['budget']->reserve( $campaign_id, $reward_type, $reward_value, $today );
		if ( false === $budget_parts ) {
			throw new User_Exception( __( '本期奖励预算已用尽，本次不扣费也不计次数。', 'sakura-imgopt' ) );
		}

		if ( ! $this->deps['budget']->spend( $campaign_id, $reward_type, $reward_value, $today, $budget_parts ) ) {
			throw new User_Exception( __( '无法核销奖励预算。', 'sakura-imgopt' ) );
		}

		$after        = array( 'points' => $this->deps['assets']->points( $user_id ), 'balance' => $this->deps['assets']->balance( $user_id ) );
		$movement_path = array();
		for ( $step_position = $position + 1; $step_position <= (int) $moved['position']; $step_position++ ) {
			$movement_path[] = array( 'type' => 'roll', 'position' => $step_position );
		}
		foreach ( $resolved['events'] as $board_event ) {
			$event_type = (string) ( $board_event['type'] ?? '' );
			$event_position = isset( $board_event['position'] ) ? (int) $board_event['position'] : (int) $resolved['final_position'];
			if ( 'move' === $event_type ) {
				$movement_path[] = array( 'type' => 'effect', 'effect' => 'move', 'position' => $event_position );
			} elseif ( 'teleport' === $event_type ) {
				$movement_path[] = array( 'type' => 'effect', 'effect' => 'teleport', 'position' => $event_position );
			}
		}
		$board_outcome = array( 'name' => $reward_name, 'type' => $reward_type, 'value' => $reward_value, 'tile_name' => $reward_name );

		$board_result = array(
			'board_id'       => (int) $board->id,
			'tile_count'     => $tile_count,
			'from'           => $position,
			'dice'           => $dice,
			'moved_to'       => (int) $moved['position'],
			'final_position' => $final,
			'reached_end'    => ! empty( $moved['reached_end'] ),
			'laps'           => $laps,
			'events'         => $resolved['events'],
			'snapshot_hash'  => (string) $board->snapshot_hash,
			'movement_path'  => $movement_path,
			'board_outcome'  => $board_outcome,
		);

		$result_json = array(
			'snapshot_hash'              => (string) ( $snapshot->snapshot_hash ?? '' ),
			'rng_proof'                  => $proof,
			'rng_verified'               => true,
			'rng_method'                 => 'dice_board_v1',
			'rng_roll'                   => $dice,
			'rng_total'                  => 6,
			'pool_id'                    => null,
			'pool_item_id'               => null,
			'prize_catalog_id'           => null,
			'conflict_policy'            => 'none',
			'board_events'               => $resolved['events'],
			'board_previous_position'    => $position,
			'board_start_position'       => $position,
			'board_roll_position'        => (int) $moved['position'],
			'board_roll_landed_position' => (int) $moved['position'],
			'movement_path'              => $movement_path,
			'board_id'                   => (int) $board->id,
			'board_snapshot_hash'        => (string) $board->snapshot_hash,
			'board_outcome'              => $board_outcome,
			'board_landed_position'      => (int) $resolved['final_position'],
			'board_reached_end'          => ! empty( $moved['reached_end'] ),
			'board_effect_laps'          => (int) $resolved['laps'],
			'board_laps_added'           => (int) $moved['laps'] + (int) $resolved['laps'],
			'board_max_laps'             => $max_laps,
			'board_limit_reached'        => $max_laps > 0 && $laps >= $max_laps,
			'board'                      => $board_result,
			'reward'                     => array( 'type' => $reward_type, 'value' => $reward_value, 'name' => $reward_name ),
		);

		if ( ! $this->deps['events']->add(
			$request_id,
			'asset_ledger',
			'success',
			array(
				'game'           => 'dice',
				'cost_type'      => $charge['type'],
				'cost_amount'    => (float) $charge['amount'],
				'cost_status'    => $cost_state,
				'prize_type'     => $reward_type,
				'prize_value'    => $reward_value,
				'award_status'   => 'awarded',
				'points_before'  => $before['points'],
				'points_after'   => $after['points'],
				'balance_before' => $before['balance'],
				'balance_after'  => $after['balance'],
			)
		) ) {
			throw new User_Exception( __( '无法写入资金变动台账。', 'sakura-imgopt' ) );
		}

		$fields  = array(
			'prize_name'         => $reward_name,
			'prize_type'         => $reward_type,
			'prize_value'        => $reward_value,
			'prize_payload'      => (string) ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $board_result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $board_result ) ),
			'cost_type'          => $charge['type'],
			'cost_amount'        => (float) $charge['amount'],
			'cost_status'        => $cost_state,
			'award_status'       => 'awarded',
			'request_status'     => 'settled',
			'fulfillment_status' => 'delivered',
			'dice_value'         => $dice,
			'board_position'     => $final,
			'board_laps'         => $laps,
			'board_id'           => (int) $board->id,
			'rng_nonce'          => (string) $rng['commitment'],
			'rng_commit'         => (string) $rng['commitment'],
			'rng_proof'          => (string) ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $proof, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $proof ) ),
			'result_json'        => (string) ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $result_json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $result_json ) ),
			'asset_points'       => $after['points'],
			'asset_balance'      => $after['balance'],
			'settled_at'         => $now,
			'updated_at'         => $now,
		);
		$updated = $this->deps['requests']->update( $request_id, $fields );
		if ( ! $updated ) {
			throw new User_Exception( __( '无法保存抽奖结果。', 'sakura-imgopt' ) );
		}

		if ( ! $board_repo->save_state( $user_id, $final, $laps, (int) $board->id ) ) {
			throw new User_Exception( __( '无法保存骰子位置。', 'sakura-imgopt' ) );
		}

		if ( ! $this->deps['events']->add( $request_id, 'settled', 'success', $result_json ) ) {
			throw new User_Exception( __( '无法写入结算事件。', 'sakura-imgopt' ) );
		}

		return array(
			'replayed'   => false,
			'settlement' => 'settled',
			'request_id' => $request_id,
			'request'    => (object) array_merge( (array) $request, $fields ),
			'prize'      => (object) array( 'name' => $reward_name, 'prize_type' => $reward_type, 'prize_value' => $reward_value ),
			'award'      => array( 'status' => 'awarded', 'payload' => array( 'board' => $board_result ) ),
			'cost'       => $charge,
			'assets_at_cost' => $after_cost,
			'board'      => $board_result,
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * Derive seed/commitment from the admission record and verify the commitment.
	 *
	 * @param object $request  Request row.
	 * @param object $snapshot Snapshot row.
	 * @return array{seed:string,commitment:string,context:string}|WP_Error
	 */
	private function rng_material( object $request, object $snapshot ) {
		$stored = json_decode( (string) ( $request->result_json ?? '' ), true );
		$context = is_array( $stored ) ? (string) ( $stored['rng_context'] ?? '' ) : '';
		if ( '' === $context ) {
			return new WP_Error( 'rng_context_missing', __( '抽奖随机上下文缺失。', 'sakura-imgopt' ) );
		}

		$seed       = $this->deps['rng']->seed( $context );
		$commitment = $this->deps['rng']->commitment( $seed, $context );
		$expected   = (string) ( $request->rng_commit ?? '' );
		if ( '' !== $expected && ! hash_equals( $expected, $commitment ) ) {
			return new WP_Error( 'rng_commitment_mismatch', __( '随机种子与预先承诺不匹配。', 'sakura-imgopt' ) );
		}

		return array( 'seed' => $seed, 'commitment' => $commitment, 'context' => $context );
	}

	/**
	 * Verify asset and lottery tables support transactions (cached five minutes).
	 *
	 * @return bool
	 */
	private function innodb_ready(): bool {
		static $checked = null;
		if ( null !== $checked ) {
			return $checked;
		}
		if ( function_exists( 'get_transient' ) ) {
			$cached = get_transient( 'sakura_lottery_innodb_ok' );
			if ( '1' === $cached ) {
				$checked = true;

				return true;
			}
			if ( '0' === $cached ) {
				$checked = false;

				return false;
			}
		}

		global $wpdb;
		$schema = new \Sakura\ImageOptimizer\Zibll\Lottery\Schema( $wpdb->prefix );
		$names  = array_values( $schema->tables() );
		$names[] = $wpdb->usermeta;
		$names[] = $wpdb->prefix . 'zibpay_card_password';
		$names = array_values( array_unique( array_filter( $names ) ) );
		$placeholders = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$sql  = "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN (" . $placeholders . ") AND engine<>'InnoDB'";
		$bad  = (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$names ) );
		$checked = 0 === $bad;
		if ( function_exists( 'set_transient' ) ) {
			set_transient( 'sakura_lottery_innodb_ok', $checked ? '1' : '0', 300 );
		}

		return $checked;
	}

	/**
	 * Cost for one game from settings.
	 *
	 * @param string $game Game key.
	 * @return array{type:string,amount:float}
	 */
	private function cost( string $game ): array {
		$type = (string) $this->deps['settings']->string( 'lottery_cost_type' );
		if ( ! in_array( $type, array( 'points', 'balance' ), true ) ) {
			return array( 'type' => 'none', 'amount' => 0.0 );
		}

		return array(
			'type'   => $type,
			'amount' => max( 0.0, (float) $this->deps['settings']->float( 'lottery_' . $game . '_cost' ) ),
		);
	}

	/**
	 * Decode snapshot items and refresh plugin/card stock.
	 *
	 * @param object $snapshot Snapshot row.
	 * @param string $game     Game key.
	 * @return array<int,array<string,mixed>>
	 */
	private function enrich_items( object $snapshot, string $game ): array {
		$data  = json_decode( (string) ( $snapshot->snapshot_json ?? '' ), true );
		$pool  = is_array( $data ) && ! empty( $data['pools'][ $game ] ) && is_array( $data['pools'][ $game ] ) ? $data['pools'][ $game ] : array();
		$items = ! empty( $pool['items'] ) && is_array( $pool['items'] ) ? $pool['items'] : array();
		if ( ! $items ) {
			return array();
		}

		$bucket_ids = array();
		foreach ( $items as $item ) {
			$bucket_ids[] = (int) ( $item['inventory_bucket_id'] ?? 0 );
		}
		$buckets = array();
		foreach ( $this->deps['prizes']->buckets( $bucket_ids ) as $row ) {
			$buckets[ (int) $row->id ] = (int) $row->stock_remaining;
		}

		$batches = array();
		$has_cards = false;
		foreach ( $items as $item ) {
			if ( Cards::is_prize( (string) ( $item['prize_type'] ?? '' ) ) ) {
				$has_cards = true;
				break;
			}
		}
		if ( $has_cards ) {
			foreach ( $this->deps['assets']->card_batches() as $batch ) {
				$batches[ (string) $batch['type'] . '|' . (string) $batch['key'] ] = (int) $batch['available'];
			}
		}

		foreach ( $items as $index => $item ) {
			$bucket_id = (int) ( $item['inventory_bucket_id'] ?? 0 );
			$plugin    = $buckets[ $bucket_id ] ?? 0;
			$is_card   = Cards::is_prize( (string) ( $item['prize_type'] ?? '' ) );
			$items[ $index ]['plugin_stock_remaining']    = $plugin;
			$items[ $index ]['effective_stock_remaining'] = $plugin;

			$config = $this->item_card_config( $item );
			if ( $is_card ) {
				$theme = $this->valid_card_config( $config ) ? (int) ( $batches[ $config['type'] . '|' . $config['key'] ] ?? 0 ) : 0;
				$items[ $index ]['effective_stock_remaining'] = Cards::effective( $plugin, $theme );
			}
			$items[ $index ]['pool_id'] = (int) ( $pool['id'] ?? $item['pool_id'] ?? 0 );
		}

		return $items;
	}

	/**
	 * Whether a card binding is a real theme inventory group.
	 *
	 * @param array{type:string,key:string} $config Config.
	 * @return bool
	 */
	private function valid_card_config( array $config ): bool {
		return Cards::accepts( $config['type'] ) && Cards::is_valid_key( $config['key'] );
	}

	/**
	 * Card type/key from an item payload or fulfillment.
	 *
	 * @param array<string,mixed> $item Item.
	 * @return array{type:string,key:string}
	 */
	private function item_card_config( array $item ): array {
		$config = array();
		if ( isset( $item['card_type'], $item['inventory_key'] ) ) {
			$config = array( 'card_type' => $item['card_type'], 'inventory_key' => $item['inventory_key'] );
		} elseif ( isset( $item['payload'] ) && is_array( $item['payload'] ) ) {
			$config = $item['payload'];
		} elseif ( isset( $item['payload'] ) && is_string( $item['payload'] ) && '' !== $item['payload'] ) {
			$decoded = json_decode( $item['payload'], true );
			$config  = is_array( $decoded ) ? $decoded : array();
		} elseif ( isset( $item['fulfillment_json'] ) ) {
			$fulfillment = json_decode( (string) $item['fulfillment_json'], true );
			$config      = is_array( $fulfillment ) && isset( $fulfillment['payload'] ) && is_array( $fulfillment['payload'] ) ? $fulfillment['payload'] : array();
		}

		return array(
			'type' => strtolower( trim( (string) ( $config['card_type'] ?? '' ) ) ),
			'key'  => trim( (string) ( $config['inventory_key'] ?? '' ) ),
		);
	}

	/**
	 * Apply the prize award.
	 *
	 * @param int    $user_id    User ID.
	 * @param object $prize      Picked prize.
	 * @param string $uuid       Request UUID.
	 * @param int    $request_id Request ID.
	 * @param string $now        Now.
	 * @return array{status:string,payload:array<string,mixed>}|WP_Error
	 */
	private function award( int $user_id, object $prize, string $uuid, int $request_id, string $now ) {
		$type  = strtolower( trim( (string) ( $prize->prize_type ?? '' ) ) );
		$value = (float) ( $prize->prize_value ?? 0 );

		if ( 'none' === $type ) {
			return array( 'status' => 'awarded', 'payload' => array() );
		}
		if ( in_array( $type, array( 'points', 'balance' ), true ) ) {
			if ( $value <= 0 || ! $this->deps['assets']->update( $user_id, $type, $value, $this->order_num( $uuid, 'award' ), __( '抽奖奖励', 'sakura-imgopt' ), (string) ( $prize->name ?? '' ) ) ) {
				return new WP_Error( 'award_failed', __( '奖品发放失败，扣除已回滚。', 'sakura-imgopt' ) );
			}

			return array( 'status' => 'awarded', 'payload' => array() );
		}
		if ( 'zib_card_pass' === $type || 'coupon' === $type ) {
			return $this->assign_card( $user_id, $prize, $uuid, $request_id, $now );
		}
		if ( in_array( $type, array( 'physical', 'virtual' ), true ) ) {
			$grant = $this->deps['grants']->enqueue( $request_id, $user_id, $prize, $uuid );

			return is_wp_error( $grant ) ? $grant : array( 'status' => $grant['status'], 'payload' => $grant['payload'] );
		}

		return array( 'status' => 'manual_pending', 'payload' => array() );
	}

	/**
	 * Claim a theme card and record its ownership.
	 *
	 * @param int    $user_id    User ID.
	 * @param object $prize      Prize.
	 * @param string $uuid       Request UUID.
	 * @param int    $request_id Request ID.
	 * @param string $now        Now.
	 * @return array{status:string,payload:array<string,mixed>}|WP_Error
	 */
	private function assign_card( int $user_id, object $prize, string $uuid, int $request_id, string $now ) {
		$config     = $this->item_card_config( (array) $prize );
		$is_coupon  = 'coupon' === $config['type'] || 'coupon' === strtolower( (string) ( $prize->prize_type ?? '' ) );
		if ( ! $this->valid_card_config( $config ) ) {
			return new WP_Error( 'card_stock_invalid', $is_coupon ? __( '主题优惠码库存配置无效。', 'sakura-imgopt' ) : __( '主题卡密库存配置无效。', 'sakura-imgopt' ) );
		}

		$catalog_id = (int) ( $prize->prize_catalog_id ?? 0 );
		$table      = $this->deps['assets']->card_table();
		$marker     = $config['key'] . '_shipped_zse_lottery_' . hash( 'sha256', $uuid . '|award|' . $catalog_id );

		$card = $this->deps['prizes']->claimed_card( $table, $config['type'], $marker );
		if ( ! $card ) {
			$claimed = $this->deps['prizes']->claim_card( $table, $config['type'], $config['key'], $marker, $now );
			if ( 1 !== $claimed ) {
				return new WP_Error( 'card_stock_exhausted', $is_coupon ? __( '主题优惠码库存刚刚发生变化，本次不扣费也不计次数。', 'sakura-imgopt' ) : __( '主题卡密库存刚刚发生变化，本次不扣费也不计次数。', 'sakura-imgopt' ) );
			}
			$card = $this->deps['prizes']->claimed_card( $table, $config['type'], $marker );
		}
		$code = $card ? (string) ( $is_coupon ? ( $card->password ?? '' ) : ( $card->card ?? '' ) ) : '';
		if ( ! $card || '' === $code ) {
			return new WP_Error( 'card_stock_assignment_failed', $is_coupon ? __( '主题优惠码库存分配失败。', 'sakura-imgopt' ) : __( '主题卡密库存分配失败。', 'sakura-imgopt' ) );
		}

		$meta = function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $card->meta ?? '' ) : @unserialize( (string) ( $card->meta ?? '' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$meta = is_array( $meta ) ? $meta : array();
		$meta['zse_lottery'] = array(
			'user_id'      => $user_id,
			'request_id'   => $request_id,
			'request_uuid' => $uuid,
			'prize_name'   => (string) ( $prize->name ?? '' ),
			'source_other' => $config['key'],
			'awarded_at'   => $now,
		);
		$serialized = function_exists( 'maybe_serialize' ) ? maybe_serialize( $meta ) : serialize( $meta ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		if ( ! $this->deps['prizes']->update_card_meta( $table, (int) $card->id, $config['type'], $marker, (string) $serialized, $now ) ) {
			return new WP_Error( 'card_stock_metadata_failed', $is_coupon ? __( '无法记录优惠码中奖归属。', 'sakura-imgopt' ) : __( '无法记录卡密中奖归属。', 'sakura-imgopt' ) );
		}

		$payload = array(
			'card_type' => $config['type'],
			'card_id'   => (int) $card->id,
		);
		if ( $is_coupon ) {
			$payload['coupon_code'] = $code;
			$payload['code']        = $code;
			$payload['password']    = $code;
			$payload['card_name']   = (string) ( $meta['title'] ?? $meta['custom_name'] ?? __( '优惠码', 'sakura-imgopt' ) );
			$payload['password_name'] = __( '优惠码', 'sakura-imgopt' );
			$payload['discount']    = $meta['discount'] ?? array();
			$payload['expire_time'] = (string) ( $meta['expire_time'] ?? '' );
		} else {
			$payload['card']          = (string) $card->card;
			$payload['password']      = (string) ( $card->password ?? '' );
			$payload['card_name']     = (string) ( $meta['custom_name'] ?? __( '卡密', 'sakura-imgopt' ) );
			$payload['password_name'] = (string) ( $meta['password_name'] ?? __( '密码', 'sakura-imgopt' ) );
		}

		return array(
			'status'  => $is_coupon ? 'coupon_ready' : 'card_ready',
			'payload' => $payload,
		);
	}

	/**
	 * Deterministic asset order number within the theme's byte budget.
	 *
	 * @param string $uuid      Request UUID.
	 * @param string $operation Operation key.
	 * @return string
	 */
	private function order_num( string $uuid, string $operation ): string {
		$compact   = str_replace( '-', '', strtolower( $uuid ) );
		$operation = preg_replace( '/[^a-z0-9_]/', '', strtolower( $operation ) ) ?: 'op';
		$fixed_max = self::ORDER_NUM_MAX - 5 - strlen( $compact );
		if ( strlen( $operation ) > $fixed_max ) {
			$operation = substr( $operation, 0, max( 1, $fixed_max - 9 ) ) . '-' . substr( hash( 'sha256', $operation ), 0, 8 );
		}
		$order = 'ZSE-' . strtoupper( $operation ) . '-' . $compact;

		return strlen( $order ) <= self::ORDER_NUM_MAX ? $order : substr( $order, 0, self::ORDER_NUM_MAX );
	}

	/**
	 * Full replay payload for a request that was already settled.
	 *
	 * The early-return path used to hand back only the request row, so the REST
	 * controller formatted an empty prize (request_id 0). Rebuild the same shape
	 * as a normal settlement so a concurrent duplicate looks identical to the
	 * winning response.
	 *
	 * @param object $request Request row.
	 * @return array<string,mixed>
	 */
	private function replay_result( object $request ): array {
		$payload = json_decode( (string) ( $request->prize_payload ?? '' ), true );
		$payload = is_array( $payload ) ? $payload : array();
		$stored  = json_decode( (string) ( $request->result_json ?? '' ), true );
		$stored  = is_array( $stored ) ? $stored : array();

		return array(
			'replayed'   => true,
			'settlement' => 'settled',
			'request_id' => (int) ( $request->id ?? 0 ),
			'request'    => $request,
			'prize'      => (object) array(
				'name'        => (string) ( $request->prize_name ?? '' ),
				'prize_type'  => (string) ( $request->prize_type ?? '' ),
				'prize_value' => (float) ( $request->prize_value ?? 0 ),
				'payload'     => $payload,
			),
			'award'      => array(
				'status'  => (string) ( $request->award_status ?? '' ),
				'payload' => $payload,
				'board'   => $stored['board'] ?? null,
			),
			'cost'       => array(
				'type'   => (string) ( $request->cost_type ?? 'none' ),
				'amount' => (float) ( $request->cost_amount ?? 0 ),
			),
			'board'      => $stored['board'] ?? null,
			'assets_at_cost' => null,
		);
	}

	/**
	 * Current wpdb error text, if any.
	 *
	 * @return string
	 */
	private function db_error_message(): string {
		global $wpdb;

		return isset( $wpdb->last_error ) ? trim( (string) $wpdb->last_error ) : '';
	}

	/**
	 * Whether an admitted request is old enough that live availability must be rechecked.
	 *
	 * Normal draws settle within a second; only crash-recovered or very late
	 * retries are allowed to outlive their snapshot without a live status check.
	 *
	 * @param object $request Request row.
	 * @param string $now     Current time.
	 * @return bool
	 */
	private function is_stale_request( object $request, string $now ): bool {
		$created = strtotime( (string) ( $request->created_at ?? '' ) );
		$current = strtotime( $now );
		if ( false === $created || false === $current ) {
			return false;
		}

		return ( $current - $created ) > self::STALE_REQUEST_SECONDS;
	}
}
