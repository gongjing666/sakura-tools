<?php
/**
 * Draw admission transaction skeleton.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use RuntimeException;
use Throwable;
use WP_Error;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Requests;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Snapshots;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Board;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db_Errors;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Transaction;

/**
 * First half of the legacy draw flow: validate, gate, register the admitted
 * request inside one transaction, and serialize per-user draws.
 *
 * Settlement (assets, prize pick, budget, grants) is intentionally NOT part of
 * this skeleton yet; draw() returns settlement="pending" so callers cannot
 * mistake it for a finished draw. The remaining steps, in legacy order, are
 * listed in the foundation facts document.
 */
final class Draw_Service {

	/**
	 * Accepted games.
	 */
	public const GAMES = array( 'wheel', 'scratch', 'dice' );

	/**
	 * Whether a request id is the UUID v4 the client is expected to send.
	 *
	 * Shared with the REST controller so a non-v4 id is rejected as 400 before
	 * any transaction instead of bubbling up as a 500 from this service.
	 *
	 * @param string $uuid Request UUID.
	 * @return bool
	 */
	public static function is_valid_uuid( string $uuid ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $uuid );
	}

	/**
	 * Transaction contract.
	 *
	 * @var Transaction
	 */
	private Transaction $tx;

	/**
	 * Requests repository.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Snapshots repository.
	 *
	 * @var Snapshots
	 */
	private Snapshots $snapshots;

	/**
	 * Settings repository.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Randomness service.
	 *
	 * @var Rng_Service
	 */
	private Rng_Service $rng;

	/**
	 * Audit service.
	 *
	 * @var Audit_Service
	 */
	private Audit_Service $audit;

	/**
	 * Dice board repository.
	 *
	 * @var Board
	 */
	private Board $board;

	/**
	 * Optional settlement half; null keeps the admission-only skeleton.
	 *
	 * @var Settlement_Service|null
	 */
	private ?Settlement_Service $settlement;

	/**
	 * Last internal database error (never exposed to the client).
	 *
	 * @var string
	 */
	private string $last_db_error = '';

	/**
	 * Store dependencies only.
	 *
	 * @param Transaction   $tx        Transactions.
	 * @param Requests      $requests  Requests repository.
	 * @param Snapshots     $snapshots Snapshots repository.
	 * @param Settings      $settings  Settings repository.
	 * @param Clock         $clock     Clock.
	 * @param Rng_Service   $rng       Randomness.
	 * @param Audit_Service       $audit      Audit.
	 * @param Board               $board      Dice board repository.
	 * @param Settlement_Service|null $settlement Optional settlement half.
	 */
	public function __construct( Transaction $tx, Requests $requests, Snapshots $snapshots, Settings $settings, Clock $clock, Rng_Service $rng, Audit_Service $audit, Board $board, ?Settlement_Service $settlement = null ) {
		$this->tx        = $tx;
		$this->requests  = $requests;
		$this->snapshots = $snapshots;
		$this->settings  = $settings;
		$this->clock     = $clock;
		$this->rng       = $rng;
		$this->audit      = $audit;
		$this->board      = $board;
		$this->settlement = $settlement;
	}

	/**
	 * Register one admitted request.
	 *
	 * @param int    $user_id User ID.
	 * @param string $game    wheel|scratch|dice.
	 * @param string $uuid    Client UUID v4.
	 * @return array{request:object,snapshot:object,settlement:string,replayed:bool}|WP_Error
	 */
	public function draw( int $user_id, string $game, string $uuid ) {
		$this->last_db_error = '';
		global $wpdb;
		if ( isset( $wpdb->last_error ) ) {
			$wpdb->last_error = '';
		}
		$game = strtolower( trim( $game ) );
		if ( ! in_array( $game, self::GAMES, true ) ) {
			return new WP_Error( 'game_disabled', __( '该玩法暂未开放。', 'sakura-imgopt' ) );
		}
		if ( ! $this->settings->bool( 'lottery_' . $game . '_enabled' ) ) {
			return new WP_Error( 'game_disabled', __( '该玩法暂未开放。', 'sakura-imgopt' ) );
		}
		if ( ! self::is_valid_uuid( $uuid ) ) {
			return new WP_Error( 'invalid_request_id', __( '请求标识无效，请刷新后重试。', 'sakura-imgopt' ) );
		}

		$existing = $this->requests->find_by_uuid( $uuid );
		if ( $existing ) {
			if ( (int) $existing->user_id !== $user_id || (string) $existing->game !== $game ) {
				return new WP_Error( 'request_conflict', __( '请求标识与用户或玩法不匹配。', 'sakura-imgopt' ) );
			}
			if ( 'admitted' !== (string) $existing->request_status || 'processing' !== (string) $existing->award_status ) {
				return array(
					'request'    => $existing,
					'snapshot'   => (object) array(),
					'settlement' => 'settled',
					'replayed'   => true,
					'prize'      => $this->format_prize( $existing ),
					'award'      => $this->format_award( $existing ),
				);
			}
		}

		$activity = $this->activity_state();
		if ( 'open' !== $activity['code'] ) {
			return new WP_Error( 'activity_' . $activity['code'], $activity['message'] );
		}

		$snapshot = $existing ? $this->snapshots->by_id( (int) $existing->snapshot_id ) : null;
		if ( ! $snapshot ) {
			$snapshot = $this->snapshots->current();
		}
		if ( ! $snapshot ) {
			return new WP_Error( 'snapshot_unpublished', __( '抽奖配置尚未发布。', 'sakura-imgopt' ) );
		}

		if ( ! $existing ) {
			$win_limit = $this->daily_win_limit_error( $user_id );
			if ( is_wp_error( $win_limit ) ) {
				return $win_limit;
			}
		}

		if ( ! $this->tx->begin() ) {
			return new WP_Error( 'draw_failed', __( '无法启动抽奖事务。', 'sakura-imgopt' ) );
		}

		try {
			$now = $this->clock->now();
			if ( ! $this->requests->lock_user_draw( $user_id, $now ) ) {
				throw new RuntimeException( __( '无法锁定用户抽奖状态。', 'sakura-imgopt' ) );
			}
			if ( function_exists( 'do_action' ) ) {
				do_action( 'sakura_lottery_draw_locked', $user_id, $uuid );
			}

			$locked = $this->requests->find_by_uuid_for_update( $uuid );
			if ( $locked ) {
				if ( (int) $locked->user_id !== $user_id || (string) $locked->game !== $game ) {
					throw new RuntimeException( __( '请求标识与用户或玩法不匹配。', 'sakura-imgopt' ) );
				}
			} else {
				$context    = implode(
					'|',
					array(
						'zse_rng_commit_v1',
						strtolower( $uuid ),
						(string) $user_id,
						$game,
						(string) (int) ( $snapshot->id ?? 0 ),
						(string) ( $snapshot->snapshot_hash ?? '' ),
						'0',
						'',
					)
				);
				$seed       = $this->rng->seed( $context );
				$commitment = $this->rng->commitment( $seed, $context );
				$commit     = array( 'rng_context' => $context );
				if ( 'dice' === $game ) {
					$board_snapshot = $this->board_snapshot( (int) ( $snapshot->campaign_id ?? 0 ) );
					if ( $board_snapshot ) {
						$commit['board_snapshot'] = $board_snapshot;
					}
				}
				$inserted   = $this->requests->insert(
					array(
						'request_uuid'       => $uuid,
						'user_id'            => $user_id,
						'game'               => $game,
						'cost_type'          => 'none',
						'cost_amount'        => 0,
						'cost_status'        => 'none',
						'award_status'       => 'processing',
						'campaign_id'        => (int) ( $snapshot->campaign_id ?? 0 ),
						'snapshot_id'        => (int) ( $snapshot->id ?? 0 ),
						'request_status'     => 'admitted',
						'fulfillment_status' => 'none',
						'rng_method'         => 'dice' === $game ? 'dice_board_v1' : (string) ( $snapshot->algorithm_version ?? 'crypto_v1' ),
						'rng_nonce'          => $commitment,
						'rng_commit'         => $commitment,
						'result_json'        => (string) ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $commit ) : json_encode( $commit ) ),
						'admitted_at'        => $now,
						'created_at'         => $now,
						'updated_at'         => $now,
					)
				);
				if ( false === $inserted ) {
					global $wpdb;
					$db_error = isset( $wpdb->last_error ) ? trim( (string) $wpdb->last_error ) : '';
					throw new RuntimeException( '' !== $db_error ? $db_error : __( '无法登记抽奖请求。', 'sakura-imgopt' ) );
				}

				$locked = $this->requests->find_by_uuid_for_update( $uuid );
				if ( ! $locked ) {
					throw new RuntimeException( __( '无法读取抽奖请求。', 'sakura-imgopt' ) );
				}
			}

			if ( ! $this->tx->commit() ) {
				throw new RuntimeException( __( '无法提交抽奖事务。', 'sakura-imgopt' ) );
			}
		} catch ( Throwable $exception ) {
			global $wpdb;
			$db_error = isset( $wpdb->last_error ) ? (string) $wpdb->last_error : '';
			$this->tx->rollback();
			$message  = '' !== $db_error ? $db_error : $exception->getMessage();
			$this->audit->record( 'draw', 'failed', $message, array( 'game' => $game ), $uuid, $user_id );

			$retryable = $this->is_retryable( $message );
			$this->last_db_error = $message;

			return new WP_Error(
				'draw_failed',
				__( '无法登记抽奖请求。', 'sakura-imgopt' ),
				array(
					'retryable' => $retryable,
					'status'    => $retryable ? 503 : 500,
				)
			);
		}

		return array(
			'request'    => $locked,
			'snapshot'   => $snapshot,
			'settlement' => 'pending',
			'replayed'   => false,
		);
	}

	/**
	 * Register, settle and recover one request with bounded database retries.
	 *
	 * @param int                    $user_id   User ID.
	 * @param string                 $game      Game.
	 * @param string                 $uuid      Request UUID.
	 * @param Admission_Service|null $admission Optional admission guard for circuit accounting.
	 * @return array<string,mixed>|WP_Error
	 */
	public function execute( int $user_id, string $game, string $uuid, ?Admission_Service $admission = null ) {
		$last     = null;
		$attempts = max( 1, min( 5, $this->settings->int( 'lottery_draw_retry_attempts' ) ) );
		for ( $attempt = 1; $attempt <= $attempts; $attempt++ ) {
			$out = $this->draw( $user_id, $game, $uuid );
			if ( is_wp_error( $out ) ) {
				$last = $out;
				if ( $attempt < $attempts && $this->is_retryable_error( $out ) ) {
					if ( function_exists( 'do_action' ) ) {
						do_action( 'sakura_lottery_draw_retry', $attempt, $out->get_error_message() );
					}
					usleep( $this->backoff_ms( $attempt ) * 1000 );
					continue;
				}

				return $out;
			}

			if ( ! empty( $out['replayed'] ) && isset( $out['request'] ) ) {
				return $this->format_result( $out['request'] );
			}

			if ( ! $this->settlement ) {
				return $out;
			}

			$request = $out['request'];
			$snapshot = ! empty( $out['snapshot']->id ) ? $out['snapshot'] : $this->snapshots->by_id( (int) $request->snapshot_id );
			if ( ! $snapshot ) {
				$last = new WP_Error( 'snapshot_missing', __( '抽奖配置快照不存在，请管理员重新发布。', 'sakura-imgopt' ) );
				$this->requests->fail( $uuid, $last->get_error_message() );

				return $last;
			}

			$result = $this->settlement->settle( (int) $request->id, $uuid, $user_id, $game, $snapshot );
			if ( ! is_wp_error( $result ) ) {
				return $result;
			}

			$fresh = $this->requests->find_by_id( (int) $request->id );
			if ( $fresh && 'settled' === (string) $fresh->request_status ) {
				return $this->format_result( $fresh );
			}

			$last = $result;
			if ( $attempt < $attempts && $this->is_retryable_error( $result ) ) {
				if ( function_exists( 'do_action' ) ) {
					do_action( 'sakura_lottery_draw_retry', $attempt, $result->get_error_message() );
				}
				usleep( $this->backoff_ms( $attempt ) * 1000 );
				continue;
			}

			if ( $this->is_retryable_error( $result ) && $admission instanceof Admission_Service ) {
				$admission->record_database_failure();
			}
			$this->requests->fail( $uuid, $result->get_error_message() );
			$this->audit->record( 'draw', 'failed', $result->get_error_message(), array( 'game' => $game, 'attempts' => $attempt ), $uuid, $user_id );

			return $result;
		}

		return $last;
	}

	/**
	 * Freeze the dice board at admission so a later edit cannot change the landing.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array<string,mixed>
	 */
	private function board_snapshot( int $campaign_id ): array {
		$board = $this->board->current( $campaign_id, Board_Service::BOARD_KEY );
		if ( ! $board ) {
			return array();
		}

		$tiles = array();
		foreach ( $this->board->tiles( (int) $board->id ) as $row ) {
			$params = json_decode( (string) ( $row->effect_params ?? '{}' ), true );
			$tiles[ (int) $row->tile_index ] = array(
				'name'          => (string) $row->name,
				'effect_type'   => (string) $row->effect_type,
				'effect_params' => is_array( $params ) ? $params : array(),
			);
		}
		$rules = json_decode( (string) ( $board->rules_json ?? '{}' ), true );

		return array(
			'id'            => (int) $board->id,
			'snapshot_hash' => (string) $board->snapshot_hash,
			'tile_count'    => (int) $board->tile_count,
			'rules'         => is_array( $rules ) ? $rules : array(),
			'tiles'         => $tiles,
		);
	}

	/**
	 * Format a settled request for idempotent replay.
	 *
	 * @param object $row Request row.
	 * @return array<string,mixed>|WP_Error
	 */
	private function format_result( object $row ) {
		if ( 'failed' === (string) ( $row->award_status ?? '' ) ) {
			return new WP_Error( 'previously_failed', (string) ( $row->error_message ?? __( '该请求此前执行失败，请重新发起一次抽奖。', 'sakura-imgopt' ) ) );
		}

		$result = json_decode( (string) ( $row->result_json ?? '' ), true );
		$result = is_array( $result ) ? $result : array();

		return array(
			'replayed'   => true,
			'settlement' => 'settled',
			'request_id' => (int) ( $row->id ?? 0 ),
			'request'    => $row,
			'prize'      => $this->format_prize( $row ),
			'award'      => $this->format_award( $row ),
			'board'      => $result['board'] ?? null,
			'cost'       => array( 'type' => (string) ( $row->cost_type ?? 'none' ), 'amount' => (float) ( $row->cost_amount ?? 0 ) ),
		);
	}

	/**
	 * Build the prize object from a stored request.
	 *
	 * @param object $row Request row.
	 * @return object
	 */
	private function format_prize( object $row ): object {
		return (object) array(
			'name'        => (string) ( $row->prize_name ?? '' ),
			'prize_type'  => (string) ( $row->prize_type ?? '' ),
			'prize_value' => (float) ( $row->prize_value ?? 0 ),
			'payload'     => json_decode( (string) ( $row->prize_payload ?? '' ), true ) ?: array(),
		);
	}

	/**
	 * Build the award payload from a stored request.
	 *
	 * @param object $row Request row.
	 * @return array<string,mixed>
	 */
	private function format_award( object $row ): array {
		$result = json_decode( (string) ( $row->result_json ?? '' ), true );

		return array(
			'status'  => (string) ( $row->award_status ?? '' ),
			'payload' => json_decode( (string) ( $row->prize_payload ?? '' ), true ) ?: array(),
			'board'   => is_array( $result ) ? ( $result['board'] ?? null ) : null,
		);
	}

	/**
	 * Daily win limit for one user.
	 *
	 * @param int $user_id User ID.
	 * @return true|WP_Error
	 */
	private function daily_win_limit_error( int $user_id ) {
		$limit = max( 0, (int) $this->settings->int( 'lottery_user_win_limit' ) );
		if ( 0 === $limit ) {
			return true;
		}

		$from = $this->clock->today() . ' 00:00:00';
		$to   = gmdate( 'Y-m-d', strtotime( $from . ' +1 day' ) ) . ' 00:00:00';
		if ( $this->requests->count_wins_between( $user_id, $from, $to ) >= $limit ) {
			return new WP_Error( 'daily_win_limit_reached', __( '你今日中奖次数已达到上限，请明天再来！', 'sakura-imgopt' ) );
		}

		return true;
	}

	/**
	 * Whether a WP_Error carries a retryable database cause.
	 *
	 * @param WP_Error $error Error.
	 * @return bool
	 */
	private function is_retryable_error( WP_Error $error ): bool {
		$data = $error->get_error_data();
		if ( is_array( $data ) && array_key_exists( 'retryable', $data ) ) {
			return (bool) $data['retryable'];
		}
		if ( '' !== $this->last_db_error ) {
			return $this->is_retryable( $this->last_db_error );
		}

		return $this->is_retryable( $error->get_error_message() );
	}

	/**
	 * Whether the database error is a safe retry condition.
	 *
	 * @param string $message Error message.
	 * @return bool
	 */
	private function is_retryable( string $message ): bool {
		return Db_Errors::is_retryable( $message );
	}

	/**
	 * Exponential retry backoff in milliseconds.
	 *
	 * @param int $attempt Attempt number (1-based).
	 * @return int
	 */
	private function backoff_ms( int $attempt ): int {
		$max = max( 0, min( 2000, $this->settings->int( 'lottery_draw_retry_backoff_ms' ) ) );
		if ( 0 === $max ) {
			return 0;
		}
		$base = random_int( max( 1, (int) ceil( $max / 2 ) ), $max );

		return min( 5000, $base * ( 1 << max( 0, $attempt - 1 ) ) );
	}

	/**
	 * Activity gate evaluated against site-local now.
	 *
	 * @return array{code:string,message:string}
	 */
	private function activity_state(): array {
		if ( '' !== (string) get_option( Schema::ERROR_OPTION, '' ) ) {
			return array( 'code' => 'maintenance', 'message' => __( '抽奖系统正在维护，请稍后再试。', 'sakura-imgopt' ) );
		}
		if ( ! $this->settings->bool( 'lottery_enabled' ) ) {
			return array( 'code' => 'disabled', 'message' => __( '活动暂未开放，请稍后再来。', 'sakura-imgopt' ) );
		}

		$now    = (int) strtotime( $this->clock->now() );
		$window = $this->settings->window();
		if ( '' !== $window['start'] && $now < (int) strtotime( $window['start'] ) ) {
			return array( 'code' => 'not_started', 'message' => __( '活动尚未开始，请到开放时间再来。', 'sakura-imgopt' ) );
		}
		if ( '' !== $window['end'] && $now > (int) strtotime( $window['end'] ) ) {
			return array( 'code' => 'ended', 'message' => __( '本期活动已结束。', 'sakura-imgopt' ) );
		}

		return array( 'code' => 'open', 'message' => '' );
	}
}
