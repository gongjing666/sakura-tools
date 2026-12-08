<?php
/**
 * Pool draft saving and item toggling.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use RuntimeException;
use Throwable;
use WP_Error;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Pools;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Cards;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Theme_Assets;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Transaction;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Wp_Db;

/**
 * Validates, stores and publishes one wheel/scratch pool.
 */
final class Pool_Service {

	/**
	 * Accepted prize types.
	 */
	public const TYPES = array( 'none', 'points', 'balance', 'zib_card_pass', 'physical', 'virtual', 'coupon' );

	/**
	 * Games the admin may address: the shared pool plus the two legacy per-game pools.
	 */
	public const POOL_GAMES = array( 'shared', 'wheel', 'scratch' );

	/**
	 * Upper bound for one batch enable/disable request.
	 */
	public const MAX_BATCH = 100;

	/**
	 * Per-item audience values; `both` keeps an item in every game.
	 */
	public const AUDIENCES = array( 'both', 'wheel', 'scratch' );

	/**
	 * Dependencies.
	 *
	 * @var array<string,object>
	 */
	private array $deps;

	/**
	 * Store dependencies.
	 *
	 * @param Db              $db      Database contract.
	 * @param Schema          $schema  Table gateway.
	 * @param Clock           $clock   Clock.
	 * @param Transaction     $tx      Transactions.
	 * @param Pools           $pools   Pools repository.
	 * @param Snapshot_Service $snapshot Snapshot publisher.
	 * @param Audit_Service   $audit   Audit.
	 * @param Theme_Assets    $assets  Theme assets.
	 */
	public function __construct(
		Db $db,
		Schema $schema,
		Clock $clock,
		Transaction $tx,
		Pools $pools,
		Snapshot_Service $snapshot,
		Audit_Service $audit,
		Theme_Assets $assets
	) {
		$this->deps = array(
			'db'       => $db,
			'schema'   => $schema,
			'clock'    => $clock,
			'tx'       => $tx,
			'pools'    => $pools,
			'snapshot' => $snapshot,
			'audit'    => $audit,
			'assets'   => $assets,
		);
	}

	/**
	 * Admin read model.
	 *
	 * @param string $game wheel|scratch.
	 * @return array<string,mixed>|WP_Error
	 */
	public function data( string $game ) {
		if ( ! self::accepts( $game ) ) {
			return new WP_Error( 'pool_game_invalid', __( '未知的奖池玩法。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}
		$campaign = $this->deps['pools']->campaign();
		if ( ! $campaign ) {
			return array(
				'game'     => $game,
				'baseline' => '',
				'items'    => array(),
				'stocks'   => $this->deps['assets']->card_batches(),
				'bindings' => array(),
				'summary'  => array( 'item_count' => 0, 'total_weight' => 0, 'effective_stock' => 0 ),
				'campaign' => 0,
			);
		}

		$items = $this->deps['pools']->items( (int) $campaign->id, $game );
		$rows  = $this->enrich( $items );

		return array(
			'game'     => $game,
			'campaign' => (int) $campaign->id,
			'baseline' => $this->deps['pools']->baseline( $items ),
			'items'    => $rows,
			'stocks'   => $this->deps['assets']->card_batches(),
			'bindings' => $this->bindings( (int) $campaign->id ),
			'summary'  => $this->summary( $rows ),
		);
	}

	/**
	 * Save a full draft.
	 *
	 * @param string $game     Game.
	 * @param array  $items    Raw items.
	 * @param string $baseline Client baseline.
	 * @param int    $user_id  User ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function save_draft( string $game, array $items, string $baseline, int $user_id ) {
		$normalized = $this->normalize( $game, $items );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		$campaign = $this->deps['pools']->campaign();
		if ( ! $campaign ) {
			return new WP_Error( 'pool_campaign_missing', __( '尚未创建抽奖活动，请先完成安装。', 'sakura-imgopt' ), array( 'status' => 409 ) );
		}

		$current  = $this->deps['pools']->items( (int) $campaign->id, $game );
		$current_baseline = $this->deps['pools']->baseline( $current );
		$conflict = $this->conflict( $baseline, $current_baseline, $current );
		if ( $conflict ) {
			return $conflict;
		}

		$tx = $this->deps['tx'];
		if ( ! $tx->begin() ) {
			return new WP_Error( 'pool_save_failed', __( '无法启动奖池保存事务。', 'sakura-imgopt' ), array( 'status' => 500 ) );
		}

		try {
			$locked = $this->deps['pools']->campaign_for_update( (int) $campaign->id );
			if ( ! $locked ) {
				throw new RuntimeException( __( '无法锁定抽奖活动。', 'sakura-imgopt' ) );
			}

			$current          = $this->deps['pools']->items( (int) $campaign->id, $game );
			$current_baseline = $this->deps['pools']->baseline( $current );
			$conflict         = $this->conflict( $baseline, $current_baseline, $current );
			if ( $conflict ) {
				$tx->rollback();

				return $conflict;
			}

			$pool = $this->ensure_pool( (int) $campaign->id, $game );
			$map  = array();
			foreach ( $current as $row ) {
				$map[ (int) $row->pool_item_id ] = $row;
			}

			// A settle can consume a bucket between the non-locking read above
			// and the absolute stock write below. Lock the buckets before
			// reconciling so the issued count and the write use one snapshot;
			// draws wait until this save commits.
			$this->lock_stock_buckets( $current );

			// 投放数量改小的时候，客户端带来的 remaining 还是旧值（99/10）。
			// 已发放数只从数据库算：新剩余 = 新投放量 − 已发放，改小到低于已发
			// 放量则明确拒绝，而不是抛一句笼统的「库存数值无效」。
			foreach ( $normalized as $index => $item ) {
				if ( $item['id'] > 0 && isset( $map[ $item['id'] ] ) ) {
					$reconciled = $this->reconcile_stock( $item, $map[ $item['id'] ] );
					if ( is_wp_error( $reconciled ) ) {
						$tx->rollback();

						return $reconciled;
					}
					$normalized[ $index ] = $reconciled;
				}
			}

			// One theme batch may back exactly one prize in the whole campaign.
			// The campaign row is locked above, so two admins saving different
			// pools serialize here instead of both passing the check.
			$foreign = $this->deps['pools']->card_bindings( (int) $campaign->id, array_keys( $map ) );
			if ( $this->deps['db'] instanceof Wp_Db && '' !== $this->deps['db']->last_error() ) {
				throw new RuntimeException( __( '无法读取奖品绑定，请稍后重试。', 'sakura-imgopt' ) );
			}
			$taken   = $this->binding_conflict( $normalized, $foreign );
			if ( $taken ) {
				$tx->rollback();

				return new WP_Error(
					'pool_item_card_stock_taken',
					sprintf(
						/* translators: 1: batch type/key, 2: prize name already using it. */
						__( '主题库存批次「%1$s」已被「%2$s」占用；同一个批次不能拆给两个奖品（轮盘与刮刮乐也不行）。', 'sakura-imgopt' ),
						(string) $taken['key'],
						(string) $taken['owner']
					),
					array( 'status' => 400 )
				);
			}

			$keep = array();
			foreach ( $normalized as $item ) {
				if ( $item['id'] > 0 ) {
					if ( ! isset( $map[ $item['id'] ] ) ) {
						throw new RuntimeException( __( '奖池条目不属于当前奖池。', 'sakura-imgopt' ) );
					}
					$this->update_item( $item, $map[ $item['id'] ] );
				} else {
					$this->insert_item( (int) $pool->id, $game, $item );
				}
				$keep[] = $item['id'];
			}

			foreach ( $map as $id => $row ) {
				if ( ! in_array( $id, $keep, true ) ) {
					$this->deps['db']->query( $this->deps['db']->prepare( 'DELETE FROM ' . $this->deps['schema']->table( 'pool_items' ) . ' WHERE id=%d', $id ) );
					$this->deps['db']->update(
						$this->deps['schema']->table( 'prize_catalog' ),
						array( 'status' => 0, 'updated_at' => $this->deps['clock']->now() ),
						array( 'id' => (int) $row->prize_catalog_id ),
						array( '%d', '%s' ),
						array( '%d' )
					);
				}
			}

			$snapshot = $this->deps['snapshot']->publish( (int) $campaign->id, $user_id );
			if ( ! $tx->commit() ) {
				throw new RuntimeException( __( '无法提交奖池保存事务。', 'sakura-imgopt' ) );
			}
		} catch ( Throwable $exception ) {
			$tx->rollback();
			$this->deps['audit']->record( 'pool', 'failed', $exception->getMessage(), array( 'game' => $game ), '', $user_id );

			return new WP_Error( 'pool_save_failed', $exception->getMessage(), array( 'status' => 500 ) );
		}

		$fresh = $this->data( $game );
		if ( ! is_wp_error( $fresh ) ) {
			$fresh['snapshot_id'] = $snapshot['id'];
		}
		$this->deps['audit']->record( 'pool', 'success', __( '奖池已保存', 'sakura-imgopt' ), array( 'game' => $game, 'snapshot_id' => $snapshot['id'] ), '', $user_id );

		return is_wp_error( $fresh ) ? $fresh : $fresh;
	}

	/**
	 * Lock the inventory buckets for the stock-backed rows in this draft.
	 *
	 * @param array<int,object> $rows Current pool rows.
	 * @return void
	 */
	private function lock_stock_buckets( array $rows ): void {
		$ids = array();

		foreach ( $rows as $row ) {
			if ( ! in_array( (string) ( $row->prize_type ?? '' ), array( 'physical', 'virtual' ), true ) ) {
				continue;
			}

			$id = (int) ( $row->inventory_bucket_id ?? 0 );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		if ( ! $ids ) {
			return;
		}

		$ids          = array_values( $ids );
		$table        = $this->deps['schema']->table( 'inventory_buckets' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$locked       = $this->deps['db']->get_results(
			$this->deps['db']->prepare(
				"SELECT id,stock_total,stock_remaining FROM {$table} WHERE id IN ({$placeholders}) FOR UPDATE",
				...$ids
			)
		);

		if ( count( $locked ) !== count( $ids ) ) {
			throw new RuntimeException( __( '无法锁定奖品库存，请稍后重试。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller converts it to a WP_Error.
		}

		$by_id = array();
		foreach ( $locked as $bucket ) {
			$by_id[ (int) $bucket->id ] = $bucket;
		}

		foreach ( $rows as $row ) {
			$id = (int) ( $row->inventory_bucket_id ?? 0 );
			if ( isset( $by_id[ $id ] ) ) {
				$row->stock_total     = (int) $by_id[ $id ]->stock_total;
				$row->stock_remaining = (int) $by_id[ $id ]->stock_remaining;
			}
		}
	}

	/**
	 * Enable or disable one item.
	 *
	 * @param string $game     Game.
	 * @param int    $id       Pool item ID.
	 * @param bool   $enabled  Target state.
	 * @param string $baseline Client baseline.
	 * @param int    $user_id  User ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function toggle( string $game, int $id, bool $enabled, string $baseline, int $user_id ) {
		if ( $id < 1 ) {
			return new WP_Error( 'pool_item_missing', __( '奖池条目不存在。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		return $this->set_status( $game, array( $id ), $enabled, $baseline, $user_id, false );
	}

	/**
	 * Enable or disable a batch of items in one transaction and one snapshot.
	 *
	 * @param string       $game     Game.
	 * @param array<mixed> $ids      Pool item IDs.
	 * @param bool         $enabled  Target state.
	 * @param string       $baseline Client baseline.
	 * @param int          $user_id  User ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function toggle_many( string $game, array $ids, bool $enabled, string $baseline, int $user_id ) {
		$ids = self::normalize_ids( $ids );

		if ( ! $ids ) {
			return new WP_Error( 'pool_items_missing', __( '请先选择奖池条目。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		return $this->set_status( $game, $ids, $enabled, $baseline, $user_id, true );
	}

	/**
	 * Normalize a client-supplied id list: positive ints, unique, bounded.
	 *
	 * @param array<mixed> $ids Raw ids.
	 * @return array<int,int>
	 */
	public static function normalize_ids( array $ids ): array {
		$clean = array();

		foreach ( $ids as $id ) {
			$id = (int) $id;

			if ( $id > 0 && ! in_array( $id, $clean, true ) ) {
				$clean[] = $id;
			}

			if ( count( $clean ) >= self::MAX_BATCH ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * Shared enable/disable implementation for one or many items.
	 *
	 * One transaction, one snapshot and one audit entry for the whole batch; the
	 * "keep at least one drawable item" guard counts the selected rows that would
	 * actually lose their active state.
	 *
	 * @param string       $game     Game.
	 * @param array<int,int> $ids    Pool item IDs.
	 * @param bool         $enabled  Target state.
	 * @param string       $baseline Client baseline.
	 * @param int          $user_id  User ID.
	 * @param bool         $batch    Batch semantics (messages and audit wording).
	 * @return array<string,mixed>|WP_Error
	 */
	private function set_status( string $game, array $ids, bool $enabled, string $baseline, int $user_id, bool $batch ) {
		if ( ! self::accepts( $game ) ) {
			return new WP_Error( 'pool_game_invalid', __( '未知的奖池玩法。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		$campaign = $this->deps['pools']->campaign();
		if ( ! $campaign ) {
			return new WP_Error( 'pool_campaign_missing', __( '尚未创建抽奖活动，请先完成安装。', 'sakura-imgopt' ), array( 'status' => 409 ) );
		}

		$current  = $this->deps['pools']->items( (int) $campaign->id, $game );
		$conflict = $this->conflict( $baseline, $this->deps['pools']->baseline( $current ), $current );
		if ( $conflict ) {
			return $conflict;
		}

		$error_code = $batch ? 'pool_toggle_batch_failed' : 'pool_toggle_failed';

		$tx = $this->deps['tx'];
		if ( ! $tx->begin() ) {
			return new WP_Error( $error_code, __( '无法启动奖池事务。', 'sakura-imgopt' ), array( 'status' => 500 ) );
		}

		$snapshot = array( 'id' => 0 );
		$changed  = 0;

		try {
			$locked = $this->deps['pools']->campaign_for_update( (int) $campaign->id );
			if ( ! $locked ) {
				throw new RuntimeException( __( '无法锁定抽奖活动。', 'sakura-imgopt' ) );
			}

			$current  = $this->deps['pools']->items( (int) $campaign->id, $game );
			$conflict = $this->conflict( $baseline, $this->deps['pools']->baseline( $current ), $current );
			if ( $conflict ) {
				$tx->rollback();

				return $conflict;
			}

			$map = array();
			foreach ( $current as $row ) {
				$map[ (int) $row->pool_item_id ] = $row;
			}

			foreach ( $ids as $id ) {
				if ( ! isset( $map[ $id ] ) ) {
					throw new RuntimeException(
						$batch
							? __( '选中的条目已不存在，请刷新后重试。', 'sakura-imgopt' )
							: __( '奖池条目不存在。', 'sakura-imgopt' )
					);
				}
			}

			$flag    = $enabled ? 1 : 0;
			$targets = array();
			foreach ( $ids as $id ) {
				$row = $map[ $id ];
				if ( (int) $row->item_status === $flag && (int) $row->catalog_status === $flag ) {
					continue;
				}
				$targets[] = $row;
			}

			// Nothing to flip: the caller already has the right state, so skip the
			// snapshot/audit noise and just hand back a fresh read model.
			if ( ! $targets ) {
				$tx->commit();

				return $this->data( $game );
			}

			if ( ! $enabled ) {
				$active    = 0;
				$disabling = 0;
				foreach ( $current as $row ) {
					if ( 1 === (int) $row->item_status && 1 === (int) $row->catalog_status && (int) $row->stock_remaining !== 0 ) {
						++$active;
					}
				}
				foreach ( $targets as $row ) {
					if ( 1 === (int) $row->item_status && 1 === (int) $row->catalog_status && (int) $row->stock_remaining !== 0 ) {
						++$disabling;
					}
				}
				if ( $active - $disabling < 1 ) {
					throw new RuntimeException( __( '至少保留一条可发奖的奖池条目。', 'sakura-imgopt' ) );
				}
			}

			$now = $this->deps['clock']->now();
			foreach ( $targets as $row ) {
				$this->deps['db']->update( $this->deps['schema']->table( 'pool_items' ), array( 'status' => $flag, 'updated_at' => $now ), array( 'id' => (int) $row->pool_item_id ), array( '%d', '%s' ), array( '%d' ) );
				$this->deps['db']->update( $this->deps['schema']->table( 'prize_catalog' ), array( 'status' => $flag, 'updated_at' => $now ), array( 'id' => (int) $row->prize_catalog_id ), array( '%d', '%s' ), array( '%d' ) );
			}

			$snapshot = $this->deps['snapshot']->publish( (int) $campaign->id, $user_id );
			$changed  = count( $targets );

			if ( ! $tx->commit() ) {
				throw new RuntimeException( __( '无法提交奖池事务。', 'sakura-imgopt' ) );
			}
		} catch ( Throwable $exception ) {
			$tx->rollback();
			$this->deps['audit']->record( 'pool', 'failed', $exception->getMessage(), array( 'game' => $game, 'items' => $ids ), '', $user_id );

			return new WP_Error( $error_code, $exception->getMessage(), array( 'status' => 400 ) );
		}

		if ( $batch ) {
			$message = $enabled
				? sprintf(
					/* translators: %d: number of pool items. */
					__( '已批量启用 %d 条奖池条目', 'sakura-imgopt' ),
					$changed
				)
				: sprintf(
					/* translators: %d: number of pool items. */
					__( '已批量停用 %d 条奖池条目', 'sakura-imgopt' ),
					$changed
				);
		} else {
			$message = $enabled ? __( '奖池条目已启用', 'sakura-imgopt' ) : __( '奖池条目已停用', 'sakura-imgopt' );
		}

		$this->deps['audit']->record(
			'pool',
			'success',
			$message,
			array(
				'game'        => $game,
				'items'       => $ids,
				'changed'     => $changed,
				'snapshot_id' => (int) ( $snapshot['id'] ?? 0 ),
			),
			'',
			$user_id
		);

		return $this->data( $game );
	}

	/**
	 * Is this a pool the admin may read or write?
	 *
	 * @param string $game Pool identifier.
	 * @return bool
	 */
	public static function accepts( string $game ): bool {
		return in_array( $game, self::POOL_GAMES, true );
	}

	/**
	 * Build a 409 payload when the client baseline is stale.
	 *
	 * @param string            $baseline Client baseline.
	 * @param string            $current  Server baseline.
	 * @param array<int,object> $items    Current items.
	 * @return WP_Error|null
	 */
	private function conflict( string $baseline, string $current, array $items ): ?WP_Error {
		if ( '' !== $baseline && hash_equals( $current, $baseline ) ) {
			return null;
		}
		if ( '' === $baseline ) {
			return null;
		}

		return new WP_Error(
			'pool_baseline_conflict',
			__( '奖池已被他人修改，请重新载入。', 'sakura-imgopt' ),
			array(
				'status' => 409,
				'data'   => array(
					'baseline' => $current,
					'items'    => $this->enrich( $items ),
					'stocks'   => $this->deps['assets']->card_batches(),
				),
			)
		);
	}

	/**
	 * Create the pool row when missing.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $game        Game.
	 * @return object
	 */
	private function ensure_pool( int $campaign_id, string $game ): object {
		$pool = $this->deps['pools']->pool( $campaign_id, $game );
		if ( $pool ) {
			return $pool;
		}

		$now  = $this->deps['clock']->now();
		$ok   = $this->deps['db']->insert(
			$this->deps['schema']->table( 'pools' ),
			array(
				'campaign_id' => $campaign_id,
				'pool_key'    => $game . '_main',
				'name'        => 'shared' === $game ? __( '共用奖池', 'sakura-imgopt' ) : ucfirst( $game ),
				'game'        => $game,
				'purpose'     => 'main',
				'status'      => 1,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		if ( false === $ok ) {
			throw new RuntimeException( __( '无法创建奖池。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller converts it to a WP_Error.
		}

		$pool = $this->deps['pools']->pool( $campaign_id, $game );
		if ( ! $pool ) {
			throw new RuntimeException( __( '无法读取新建的奖池。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller converts it to a WP_Error.
		}

		return $pool;
	}

	/**
	 * Validate and normalize draft items.
	 *
	 * @param string $game  Game.
	 * @param array  $items Raw items.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private function normalize( string $game, array $items ) {
		if ( ! self::accepts( $game ) ) {
			return new WP_Error( 'pool_game_invalid', __( '未知的奖池玩法。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}
		if ( ! $items ) {
			return new WP_Error( 'pool_empty', __( '奖池至少需要一条奖品。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		$out     = array();
		$enabled = 0;
		$batches = null;
		$bound   = array();
		foreach ( $items as $raw ) {
			if ( ! is_array( $raw ) ) {
				return new WP_Error( 'pool_item_invalid', __( '奖池条目格式无效。', 'sakura-imgopt' ), array( 'status' => 400 ) );
			}

			$id    = max( 0, (int) ( $raw['id'] ?? 0 ) );
			$name  = trim( wp_strip_all_tags( (string) ( $raw['name'] ?? '' ) ) );
			$type  = strtolower( trim( (string) ( $raw['prize_type'] ?? '' ) ) );
			$value = (float) ( $raw['prize_value'] ?? 0 );
			$weight = max( 1, min( 1000000, (int) ( $raw['weight'] ?? 1 ) ) );
			$limit = max( 0, min( 1000000, (int) ( $raw['per_user_limit'] ?? 0 ) ) );
			$sort  = max( -1000000, min( 1000000, (int) ( $raw['sort_order'] ?? 0 ) ) );
			$status = ! empty( $raw['status'] ) ? 1 : 0;
			$audience = strtolower( trim( (string) ( $raw['audience'] ?? 'both' ) ) );
			$audience = '' === $audience ? 'both' : $audience;
			$is_card  = Cards::is_prize( $type );
			$is_stock = in_array( $type, array( 'physical', 'virtual' ), true );
			$total    = $is_stock ? (int) ( $raw['stock_total'] ?? -1 ) : -1;
			$remain   = $is_stock ? (int) ( $raw['stock_remaining'] ?? $total ) : -1;

			if ( '' === $name || mb_strlen( $name ) > 190 ) {
				return new WP_Error( 'pool_item_name', __( '奖品名称不能为空且不能超过 190 字。', 'sakura-imgopt' ), array( 'status' => 400 ) );
			}
			if ( ! in_array( $type, self::TYPES, true ) ) {
				return new WP_Error( 'pool_item_type', __( '奖品类型无效。', 'sakura-imgopt' ), array( 'status' => 400 ) );
			}
			if ( ! in_array( $audience, self::AUDIENCES, true ) ) {
				return new WP_Error( 'pool_item_audience', __( '奖品归属无效。', 'sakura-imgopt' ), array( 'status' => 400 ) );
			}
			if ( $value < 0 || $value > 100000000 ) {
				return new WP_Error( 'pool_item_value', __( '奖品金额超出范围。', 'sakura-imgopt' ), array( 'status' => 400 ) );
			}
			if ( $total < -1 || $remain < -1 || ( $total >= 0 && $remain > $total ) ) {
				return new WP_Error( 'pool_item_stock', __( '库存数值无效。', 'sakura-imgopt' ), array( 'status' => 400 ) );
			}
			if ( 1 === $status && 0 !== $remain ) {
				++$enabled;
			}

			// Merge the editable fulfillment flags into whatever the row already
			// carries, so a round trip through the admin form never drops the
			// card binding. A card row binds exactly one theme batch; other types
			// never keep a stale binding.
			$fulfill = array();
			if ( isset( $raw['fulfillment_json'] ) ) {
				$decoded = is_array( $raw['fulfillment_json'] ) ? $raw['fulfillment_json'] : json_decode( (string) $raw['fulfillment_json'], true );
				$fulfill = is_array( $decoded ) ? $decoded : array();
			}
			$payload = isset( $fulfill['payload'] ) && is_array( $fulfill['payload'] ) ? $fulfill['payload'] : array();
			if ( $is_card ) {
				$card_type     = sanitize_key( (string) ( $raw['card_type'] ?? $payload['card_type'] ?? '' ) );
				$inventory_key = sanitize_text_field( (string) ( $raw['inventory_key'] ?? $payload['inventory_key'] ?? '' ) );
				if ( ! Cards::accepts( $card_type ) || ! Cards::is_valid_key( $inventory_key ) ) {
					return new WP_Error( 'pool_item_card_stock', __( '请选择子比主题后台已创建的卡密/优惠码库存。', 'sakura-imgopt' ), array( 'status' => 400 ) );
				}
				if ( null === $batches ) {
					$batches = $this->batches();
				}
				$batch_key = $card_type . '|' . $inventory_key;
				if ( ! isset( $batches[ $batch_key ] ) ) {
					return new WP_Error( 'pool_item_card_stock_missing', __( '所选主题库存批次已不存在，请重新选择。', 'sakura-imgopt' ), array( 'status' => 400 ) );
				}
				if ( isset( $bound[ $batch_key ] ) ) {
					return new WP_Error( 'pool_item_card_stock_duplicate', __( '同一个主题库存批次只能绑定一个奖品（轮盘与刮刮乐也不能各绑一次）；请为该奖品在子比主题后台单独创建一个批次。', 'sakura-imgopt' ), array( 'status' => 400 ) );
				}
				$bound[ $batch_key ]  = true;
				$payload['card_type'] = $card_type;
				$payload['inventory_key'] = $inventory_key;
			} else {
				unset( $payload['card_type'], $payload['inventory_key'] );
			}
			if ( 'virtual' === $type ) {
				$payload['instructions'] = sanitize_textarea_field( (string) ( $raw['virtual_instructions'] ?? $payload['instructions'] ?? '' ) );
			} else {
				unset( $payload['instructions'] );
			}
			// Rows saved before the per-item repeat flag was removed keep its
			// meaning: "once per user" is now spelled per_user_limit=1. Without
			// this, unchecking that box would silently become repeatable when
			// the global switch is on.
			if ( 0 === $limit && array_key_exists( 'allow_repeat', $fulfill ) && empty( $fulfill['allow_repeat'] ) ) {
				$limit = 1;
			}
			unset( $fulfill['allow_repeat'] );
			$fulfill['payload'] = $payload;
			$fulfillment        = (string) wp_json_encode( $fulfill );

			$image   = esc_url_raw( trim( (string) ( $raw['image_url'] ?? '' ) ) );
			$display = '' === $image ? '' : (string) wp_json_encode( array( 'image_url' => $image ) );

			$out[] = array(
				'id'               => $id,
				'display_json'     => $display,
				'name'             => $name,
				'prize_type'       => $type,
				'prize_value'      => 'points' === $type ? round( $value ) : ( 'balance' === $type ? round( $value, 2 ) : 0.0 ),
				'weight'           => $weight,
				'per_user_limit'   => $limit,
				'sort_order'       => $sort,
				'status'           => $status,
				'audience'         => $audience,
				'stock_total'      => $total,
				'stock_remaining'  => $remain,
				'fulfillment_json' => $fulfillment,
			);
		}

		if ( $enabled < 1 ) {
			return new WP_Error( 'pool_no_enabled', __( '至少需要一条有库存的启用奖品。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		return $out;
	}

	/**
	 * Keep the issued count when an operator changes the 投放数量 of a stock row.
	 *
	 * @param array<string,mixed> $item Normalized item.
	 * @param object              $row  Current database row.
	 * @return array<string,mixed>|WP_Error
	 */
	private function reconcile_stock( array $item, object $row ) {
		if ( ! in_array( (string) $item['prize_type'], array( 'physical', 'virtual' ), true ) ) {
			$item['stock_total']     = -1;
			$item['stock_remaining'] = -1;

			return $item;
		}

		$old_total   = (int) $row->stock_total;
		$old_remain  = (int) $row->stock_remaining;
		$issued      = $old_total >= 0 && $old_remain >= 0 ? max( 0, $old_total - $old_remain ) : 0;
		$new_total   = (int) $item['stock_total'];

		if ( $new_total >= 0 && $new_total < $issued ) {
			return new WP_Error(
				'pool_item_stock_below_issued',
				sprintf(
					/* translators: 1: prize name, 2: issued count. */
					__( '「%1$s」已发放 %2$d 份，投放数量不能小于已发放数量。', 'sakura-imgopt' ),
					(string) $item['name'],
					$issued
				),
				array( 'status' => 400 )
			);
		}

		$item['stock_remaining'] = $new_total < 0 ? -1 : $new_total - $issued;

		return $item;
	}

	/**
	 * Update one existing item across the three tables.
	 *
	 * @param array<string,mixed> $item Normalized item.
	 * @param object              $row  Current row.
	 * @return void
	 */
	private function update_item( array $item, object $row ): void {
		$now = $this->deps['clock']->now();

		$this->deps['db']->update(
			$this->deps['schema']->table( 'prize_catalog' ),
			array(
				'name'            => $item['name'],
				'prize_type'      => $item['prize_type'],
				'prize_value'     => $item['prize_value'],
				'fulfillment_json' => $item['fulfillment_json'],
				'display_json'    => $item['display_json'],
				'status'          => $item['status'],
				'updated_at'      => $now,
			),
			array( 'id' => (int) $row->prize_catalog_id ),
			array( '%s', '%s', '%f', '%s', '%s', '%d', '%s' ),
			array( '%d' )
		);

		$this->deps['db']->update(
			$this->deps['schema']->table( 'inventory_buckets' ),
			array( 'stock_total' => $item['stock_total'], 'stock_remaining' => $item['stock_remaining'], 'updated_at' => $now ),
			array( 'id' => (int) $row->inventory_bucket_id ),
			array( '%d', '%d', '%s' ),
			array( '%d' )
		);

		$this->deps['db']->update(
			$this->deps['schema']->table( 'pool_items' ),
			array(
				'weight'         => $item['weight'],
				'per_user_limit' => $item['per_user_limit'],
				'sort_order'     => $item['sort_order'],
				'status'         => $item['status'],
				'audience'       => $item['audience'],
				'updated_at'     => $now,
			),
			array( 'id' => $item['id'] ),
			array( '%d', '%d', '%d', '%d', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Insert one new item and its catalog/bucket rows.
	 *
	 * @param int                 $pool_id Pool ID.
	 * @param string              $game    Game.
	 * @param array<string,mixed> $item    Normalized item.
	 * @return void
	 */
	private function insert_item( int $pool_id, string $game, array $item ): void {
		$now  = $this->deps['clock']->now();
		$seed = substr( md5( $game . '|' . $item['name'] . '|' . $now . '|' . random_int( 1, 1000000 ) ), 0, 20 );

		$catalog = $this->deps['db']->insert(
			$this->deps['schema']->table( 'prize_catalog' ),
			array(
				'prize_key'       => 'pool_' . $game . '_' . $seed,
				'name'            => $item['name'],
				'prize_type'      => $item['prize_type'],
				'prize_value'     => $item['prize_value'],
				'fulfillment_json' => $item['fulfillment_json'],
				'display_json'    => $item['display_json'],
				'status'          => $item['status'],
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);
		if ( false === $catalog ) {
			throw new RuntimeException( __( '无法写入奖品目录。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller converts it to a WP_Error.
		}

		$bucket = $this->deps['db']->insert(
			$this->deps['schema']->table( 'inventory_buckets' ),
			array(
				'campaign_id'      => (int) $this->deps['pools']->campaign()->id,
				'prize_catalog_id' => (int) $catalog,
				'inventory_key'    => 'inv_' . $game . '_' . $seed,
				'stock_total'      => $item['stock_total'],
				'stock_remaining'  => $item['stock_remaining'],
				'updated_at'       => $now,
			)
		);
		if ( false === $bucket ) {
			throw new RuntimeException( __( '无法写入库存桶。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller converts it to a WP_Error.
		}

		$ok = $this->deps['db']->insert(
			$this->deps['schema']->table( 'pool_items' ),
			array(
				'pool_id'            => $pool_id,
				'prize_catalog_id'   => (int) $catalog,
				'inventory_bucket_id' => (int) $bucket,
				'item_key'           => 'item_' . $seed,
				'audience'           => $item['audience'],
				'weight'             => $item['weight'],
				'per_user_limit'     => $item['per_user_limit'],
				'sort_order'         => $item['sort_order'],
				'status'             => $item['status'],
				'created_at'         => $now,
				'updated_at'         => $now,
			)
		);
		if ( false === $ok ) {
			throw new RuntimeException( __( '无法写入奖池条目。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller converts it to a WP_Error.
		}
	}

	/**
	 * Enrich rows with theme card stock.
	 *
	 * @param array<int,object> $items Rows.
	 * @return array<int,array<string,mixed>>
	 */
	private function enrich( array $items ): array {
		$batches = $this->batches();
		$out     = array();
		foreach ( $items as $row ) {
			$fulfill = array();
			if ( '' !== (string) ( $row->fulfillment_json ?? '' ) ) {
				$decoded = json_decode( (string) $row->fulfillment_json, true );
				$fulfill = is_array( $decoded ) ? $decoded : array();
			}
			$payload = isset( $fulfill['payload'] ) && is_array( $fulfill['payload'] ) ? $fulfill['payload'] : array();

			$type    = (string) $row->prize_type;
			$is_card = Cards::is_prize( $type );
			$config  = array(
				'type' => $is_card ? strtolower( (string) ( $payload['card_type'] ?? '' ) ) : '',
				'key'  => $is_card ? (string) ( $payload['inventory_key'] ?? '' ) : '',
			);
			$bound   = $is_card && Cards::accepts( $config['type'] ) && Cards::is_valid_key( $config['key'] );
			$batch   = $bound ? ( $batches[ $config['type'] . '|' . $config['key'] ] ?? null ) : null;
			$theme       = $batch ? (int) $batch['available'] : 0;
			$theme_total = $batch ? (int) $batch['total'] : 0;

			$image = '';
			if ( '' !== (string) ( $row->display_json ?? '' ) ) {
				$shown = json_decode( (string) $row->display_json, true );
				$image = is_array( $shown ) ? (string) ( $shown['image_url'] ?? '' ) : '';
			}

			$plugin    = (int) $row->stock_remaining;
			$effective = $is_card ? Cards::effective( $plugin, $theme ) : $plugin;

			$out[] = array(
				'id'                 => (int) $row->pool_item_id,
				'pool_id'            => (int) $row->pool_id,
				'name'               => (string) $row->name,
				'prize_type'         => $type,
				'prize_value'        => (float) $row->prize_value,
				'prize_catalog_id'   => (int) $row->prize_catalog_id,
				'inventory_bucket_id' => (int) $row->inventory_bucket_id,
				'weight'             => (int) $row->weight,
				'per_user_limit'     => (int) $row->per_user_limit,
				'sort_order'         => (int) $row->sort_order,
				'audience'           => (string) ( $row->audience ?? 'both' ),
				'status'             => (int) $row->item_status,
				'catalog_status'     => (int) $row->catalog_status,
				'stock_total'        => (int) $row->stock_total,
				'stock_remaining'    => $plugin,
				'theme_stock_remaining' => $theme,
				'theme_stock_total'  => $theme_total,
				'effective_stock_remaining' => $effective,
				'virtual_instructions' => (string) ( $payload['instructions'] ?? '' ),
				'fulfillment_json'   => (string) ( $row->fulfillment_json ?? '' ),
				'display_json'       => (string) ( $row->display_json ?? '' ),
				'image_url'          => $image,
				'card_type'          => $config['type'],
				'inventory_key'      => $config['key'],
			);
		}

		return $out;
	}

	/**
	 * Summary counters.
	 *
	 * @param array<int,array<string,mixed>> $rows Enriched rows.
	 * @return array<string,int>
	 */
	private function summary( array $rows ): array {
		$weight = 0;
		$stock  = 0;
		$count  = 0;
		foreach ( $rows as $row ) {
			if ( 1 !== (int) $row['status'] || 1 !== (int) $row['catalog_status'] ) {
				continue;
			}
			++$count;
			$weight += (int) $row['weight'];
			$stock  += max( 0, (int) $row['effective_stock_remaining'] );
		}

		return array( 'item_count' => $count, 'total_weight' => $weight, 'effective_stock' => $stock );
	}

	/**
	 * Theme card batches keyed by `type|key`.
	 *
	 * @return array<string,array{type:string,key:string,available:int,total:int}>
	 */
	private function batches(): array {
		$map = array();
		foreach ( $this->deps['assets']->card_batches() as $batch ) {
			if ( ! is_array( $batch ) || ! isset( $batch['type'], $batch['key'] ) ) {
				continue;
			}
			$map[ (string) $batch['type'] . '|' . (string) $batch['key'] ] = $batch;
		}

		return $map;
	}

	/**
	 * Every batch binding in the campaign, for the admin's occupancy options.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array<int,array{pool_item_id:int,pool_game:string,name:string,type:string,key:string}>
	 */
	private function bindings( int $campaign_id ): array {
		$out = array();
		foreach ( $this->deps['pools']->card_bindings( $campaign_id ) as $row ) {
			$binding = Cards::binding( (string) ( $row->fulfillment_json ?? '' ) );
			if ( ! Cards::accepts( $binding['type'] ) || ! Cards::is_valid_key( $binding['key'] ) ) {
				continue;
			}
			$out[] = array(
				'pool_item_id' => (int) ( $row->pool_item_id ?? 0 ),
				'pool_game'    => (string) ( $row->pool_game ?? '' ),
				'name'         => (string) ( $row->name ?? '' ),
				'type'         => $binding['type'],
				'key'          => $binding['key'],
			);
		}

		return $out;
	}

	/**
	 * First draft binding that another pool already owns.
	 *
	 * @param array<int,array<string,mixed>> $items   Normalized draft.
	 * @param array<int,object>              $foreign Other pools' card items.
	 * @return array{key:string,owner:string,prize:string}|null
	 */
	private function binding_conflict( array $items, array $foreign ): ?array {
		$own = array();
		foreach ( $items as $item ) {
			$binding = Cards::binding( (string) ( $item['fulfillment_json'] ?? '' ) );
			if ( Cards::accepts( $binding['type'] ) && Cards::is_valid_key( $binding['key'] ) ) {
				$own[ $binding['type'] . '|' . $binding['key'] ] = (string) ( $item['name'] ?? '' );
			}
		}
		if ( ! $own ) {
			return null;
		}

		foreach ( $foreign as $row ) {
			if ( ! is_object( $row ) ) {
				continue;
			}
			$binding = Cards::binding( (string) ( $row->fulfillment_json ?? '' ) );
			if ( ! Cards::accepts( $binding['type'] ) || ! Cards::is_valid_key( $binding['key'] ) ) {
				continue;
			}
			$key = $binding['type'] . '|' . $binding['key'];
			if ( isset( $own[ $key ] ) ) {
				return array(
					'key'   => $binding['type'] . ' / ' . $binding['key'],
					'owner' => (string) ( $row->name ?? '' ),
					'prize' => $own[ $key ],
				);
			}
		}

		return null;
	}
}
