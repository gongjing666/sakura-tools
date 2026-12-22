<?php
/**
 * Cutover inspection, option re-entry, snapshot projection and verification.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use RuntimeException;
use WP_Error;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Pools;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * Read-only checks plus the two explicit cutover writes.
 */
final class Migration_Service {

	/**
	 * Legacy option holding the 43 lottery keys.
	 */
	public const LEGACY_OPTION = 'zse_options';

	/**
	 * Dependencies.
	 *
	 * @var array<string,object>
	 */
	private array $deps;

	/**
	 * Store dependencies.
	 *
	 * @param Db               $db         Database.
	 * @param Schema           $schema     Table gateway.
	 * @param Clock            $clock      Clock.
	 * @param Pools            $pools      Pools repository.
	 * @param Settings         $settings   Settings.
	 * @param Snapshot_Service $snapshots  Snapshot publisher.
	 */
	public function __construct( Db $db, Schema $schema, Clock $clock, Pools $pools, Settings $settings, Snapshot_Service $snapshots ) {
		$this->deps = array( 'db' => $db, 'schema' => $schema, 'clock' => $clock, 'pools' => $pools, 'settings' => $settings, 'snapshots' => $snapshots );
	}

	/**
	 * Cutover preflight/verification snapshot.
	 *
	 * @return array<string,mixed>
	 */
	public function inspect(): array {
		global $wpdb;

		$prefix = $wpdb->prefix;
		$old    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE %s', $prefix . 'zse_lottery_%' ) );
		$new    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE %s', $prefix . 'sakura_lottery_%' ) );

		$legacy = get_option( self::LEGACY_OPTION, array() );
		$legacy = is_array( $legacy ) ? array_filter( $legacy, static fn( $key ) => 0 === strpos( (string) $key, 'lottery_' ), ARRAY_FILTER_USE_KEY ) : array();
		$current = get_option( Settings::OPTION, array() );
		$campaign = $this->deps['pools']->campaign();

		$snapshot = null;
		$pools    = array();
		if ( $campaign ) {
			$table = $this->deps['schema']->table( 'probability_snapshots' );
			$snapshot = $this->deps['db']->get_row( $this->deps['db']->prepare( "SELECT * FROM {$table} WHERE id=%d", (int) ( $campaign->current_snapshot_id ?? 0 ) ) );
			if ( $snapshot ) {
				$json  = json_decode( (string) $snapshot->snapshot_json, true );
				$pools = is_array( $json['pools'] ?? null ) ? $json['pools'] : array();
			}
		}

		return array(
			'old_tables'      => $old,
			'new_tables'      => $new,
			'legacy_keys'     => count( $legacy ),
			'new_option_keys' => is_array( $current ) ? count( $current ) : 0,
			'campaign_id'     => $campaign ? (int) $campaign->id : 0,
			'snapshot_id'     => $snapshot ? (int) $snapshot->id : 0,
			'snapshot_version' => $snapshot ? (int) $snapshot->version : 0,
			'snapshot_hash'   => $snapshot ? (string) $snapshot->snapshot_hash : '',
			'pool_items'      => array(
				'wheel'   => count( $pools['wheel']['items'] ?? array() ),
				'scratch' => count( $pools['scratch']['items'] ?? array() ),
			),
			'cron'            => (bool) wp_next_scheduled( 'sakura_lottery_process_grants' ),
		);
	}

	/**
	 * Map the legacy lottery keys onto the new option.
	 *
	 * @param bool $apply Write the sanitized option.
	 * @return array<string,mixed>|WP_Error
	 */
	public function import_options( bool $apply ) {
		$legacy = get_option( self::LEGACY_OPTION, array() );
		if ( ! is_array( $legacy ) ) {
			return new WP_Error( 'migration_option_missing', __( '未找到旧插件配置。', 'sakura-imgopt' ), array( 'status' => 404 ) );
		}

		$picked = array();
		foreach ( Settings::DEFAULTS as $key => $unused ) {
			if ( array_key_exists( $key, $legacy ) ) {
				$picked[ $key ] = $legacy[ $key ];
			}
		}
		// The retired pair is not a documented key any more; fold it into the
		// single window so a cutover does not open the activity forever.
		if ( array_key_exists( 'lottery_start_at', $legacy ) || array_key_exists( 'lottery_end_at', $legacy ) ) {
			$picked[ Settings::WINDOW_KEY ] = array(
				'start' => (string) ( $legacy['lottery_start_at'] ?? '' ),
				'end'   => (string) ( $legacy['lottery_end_at'] ?? '' ),
			);
		}
		$mapped = Settings::sanitize( $picked );
		$current = get_option( Settings::OPTION, array() );
		$current = is_array( $current ) ? $current : array();
		$changed = array();
		$unchanged = 0;
		foreach ( $mapped as $key => $value ) {
			if ( ! array_key_exists( $key, $current ) || $current[ $key ] !== $value ) {
				$changed[ $key ] = array( 'from' => $current[ $key ] ?? null, 'to' => $value );
			} else {
				++$unchanged;
			}
		}
		if ( $apply ) {
			update_option( Settings::OPTION, $mapped, false );
		}

		return array(
			'legacy_lottery_keys' => count( $picked ),
			'mapped_keys'         => count( $mapped ),
			'applied'             => $apply,
			'changed_count'       => count( $changed ),
			'unchanged_count'     => $unchanged,
			'changed'             => $changed,
			'values'              => $mapped,
		);
	}

	/**
	 * Publish a fresh snapshot from the renamed pools.
	 *
	 * @param int $user_id Publisher.
	 * @return array<string,mixed>|WP_Error
	 */
	public function publish_snapshot( int $user_id ) {
		$campaign = $this->deps['pools']->campaign();
		if ( ! $campaign ) {
			return new WP_Error( 'migration_campaign_missing', __( '未找到 main 活动。', 'sakura-imgopt' ), array( 'status' => 404 ) );
		}

		try {
			return $this->deps['snapshots']->publish( (int) $campaign->id, $user_id, true );
		} catch ( RuntimeException $exception ) {
			return new WP_Error( 'pool_empty', $exception->getMessage(), array( 'status' => 409 ) );
		}
	}

	/**
	 * Copy legacy per-game pools into the shared pool.
	 *
	 * The shared pool is the authoritative admin model. Older installs that
	 * still draw from the wheel/scratch pools therefore need a one-time copy;
	 * otherwise the admin shows an empty shared pool while the front end keeps
	 * rendering the legacy pools through the fallback.
	 *
	 * Each legacy item keeps its own audience, weight and stock bucket. Copying
	 * per game (rather than merging by prize name) preserves the old per-game
	 * odds. The legacy pools are left untouched so the cutover can be rolled
	 * back.
	 *
	 * @param bool $apply Write the copy. False only reports what would happen.
	 * @return array<string,mixed>|WP_Error
	 */
	public function import_legacy_pools( bool $apply = false ) {
		$campaign = $this->deps['pools']->campaign();
		if ( ! $campaign ) {
			return new WP_Error( 'migration_campaign_missing', __( '未找到 main 活动。', 'sakura-imgopt' ), array( 'status' => 404 ) );
		}

		$shared = $this->deps['pools']->items( (int) $campaign->id, 'shared' );
		if ( $shared ) {
			return new WP_Error( 'migration_shared_not_empty', __( '共用奖池已有条目，停止导入旧池，避免重复。', 'sakura-imgopt' ), array( 'status' => 409 ) );
		}

		$tables = $this->deps['schema']->tables();
		$rows   = $this->deps['db']->get_results(
			$this->deps['db']->prepare(
				"SELECT i.*,p.game FROM {$tables['pool_items']} i JOIN {$tables['pools']} p ON p.id=i.pool_id WHERE p.campaign_id=%d AND p.game IN ('wheel','scratch') AND p.purpose='main' ORDER BY p.game ASC,i.sort_order ASC,i.id ASC",
				(int) $campaign->id
			)
		);
		if ( ! $rows ) {
			return new WP_Error( 'migration_legacy_pools_empty', __( '没有可导入的旧轮盘/刮刮乐奖池。', 'sakura-imgopt' ), array( 'status' => 404 ) );
		}

		if ( ! $apply ) {
			return array(
				'legacy_items' => count( $rows ),
				'apply'        => false,
				'shared_pool'  => false,
			);
		}

		$pool = $this->deps['pools']->pool( (int) $campaign->id, 'shared' );
		if ( ! $pool ) {
			$pool_id = $this->deps['db']->insert(
				$tables['pools'],
				array(
					'campaign_id' => (int) $campaign->id,
					'pool_key'    => 'shared_main',
					'name'        => __( '共用奖池', 'sakura-imgopt' ),
					'game'        => 'shared',
					'purpose'     => 'main',
					'status'      => 1,
					'created_at'  => $this->deps['clock']->now(),
					'updated_at'  => $this->deps['clock']->now(),
				)
			);
			if ( false === $pool_id ) {
				return new WP_Error( 'migration_shared_pool_failed', __( '无法创建共用奖池。', 'sakura-imgopt' ), array( 'status' => 500 ) );
			}
			$pool = $this->deps['pools']->pool( (int) $campaign->id, 'shared' );
		}
		if ( ! $pool ) {
			return new WP_Error( 'migration_shared_pool_missing', __( '无法读取共用奖池。', 'sakura-imgopt' ), array( 'status' => 500 ) );
		}

		$map     = array();
		$created = 0;
		$skipped = 0;
		$now     = $this->deps['clock']->now();
		foreach ( $rows as $row ) {
			$old_id = (int) $row->id;
			$key    = (string) $row->item_key;
			$exists = $this->deps['db']->get_var(
				$this->deps['db']->prepare(
					"SELECT id FROM {$tables['pool_items']} WHERE pool_id=%d AND item_key=%s LIMIT 1",
					(int) $pool->id,
					$key
				)
			);
			if ( $exists ) {
				$map[ $old_id ] = (int) $exists;
				++$skipped;
				continue;
			}

			$new_id = $this->deps['db']->insert(
				$tables['pool_items'],
				array(
					'pool_id'            => (int) $pool->id,
					'prize_catalog_id'   => (int) $row->prize_catalog_id,
					'inventory_bucket_id' => null === $row->inventory_bucket_id ? null : (int) $row->inventory_bucket_id,
					'item_key'           => $key,
					'audience'           => (string) $row->game,
					'weight'             => (int) $row->weight,
					'per_user_limit'     => (int) $row->per_user_limit,
					'conflict_policy'    => (string) $row->conflict_policy,
					'fallback_item_id'   => null,
					'sort_order'         => (int) $row->sort_order,
					'status'             => (int) $row->status,
					'created_at'         => $now,
					'updated_at'         => $now,
				)
			);
			if ( false === $new_id ) {
				return new WP_Error( 'migration_pool_item_failed', __( '导入旧奖池条目失败。', 'sakura-imgopt' ), array( 'status' => 500 ) );
			}
			$map[ $old_id ] = (int) $new_id;
			++$created;
		}

		foreach ( $rows as $row ) {
			$old_fallback = (int) ( $row->fallback_item_id ?? 0 );
			if ( $old_fallback <= 0 || ! isset( $map[ (int) $row->id ], $map[ $old_fallback ] ) ) {
				continue;
			}
			$this->deps['db']->update(
				$tables['pool_items'],
				array( 'fallback_item_id' => $map[ $old_fallback ] ),
				array( 'id' => $map[ (int) $row->id ] ),
				array( '%d' ),
				array( '%d' )
			);
		}

		try {
			$snapshot = $this->deps['snapshots']->publish( (int) $campaign->id, 0, true );
		} catch ( RuntimeException $exception ) {
			return new WP_Error( 'migration_snapshot_failed', $exception->getMessage(), array( 'status' => 500 ) );
		}

		return array(
			'legacy_items' => count( $rows ),
			'created'      => $created,
			'skipped'      => $skipped,
			'shared_pool'  => (int) $pool->id,
			'snapshot'     => $snapshot,
			'apply'        => true,
		);
	}

	/**
	 * Post-cutover acceptance checks.
	 *
	 * @return array{pass:bool,checks:array<string,bool>}
	 */
	public function verify(): array {
		$data      = $this->inspect();
		$board     = 0;
		$board_ok  = false;
		global $wpdb;
		$schema = $this->deps['schema'];

		$count = function ( string $key ) use ( $wpdb, $schema ): int {
			global $wpdb;
			$table = $schema->table( $key );

			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name.
		};

		if ( $data['new_tables'] > 0 ) {
			$board = $count( 'board_tiles' );
			$boards = $schema->table( 'boards' );
			$row    = $wpdb->get_row( "SELECT * FROM {$boards} WHERE board_key='main' ORDER BY id ASC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name.
			if ( is_array( $row ) ) {
				$board_tiles = $schema->table( 'board_tiles' );
				$tiles       = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$board_tiles} WHERE board_id=%d AND status=1 ORDER BY tile_index ASC", (int) $row['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name.
				$shaped = array();
				foreach ( (array) $tiles as $tile ) {
					$params = json_decode( (string) ( $tile['effect_params'] ?? '{}' ), true );
					$shaped[ (int) $tile['tile_index'] ] = array( 'name' => (string) $tile['name'], 'effect_type' => (string) $tile['effect_type'], 'effect_params' => is_array( $params ) ? $params : array() );
				}
				$rules = json_decode( (string) ( $row['rules_json'] ?? '{}' ), true );
				$rules = is_array( $rules ) ? $rules : array();
				$sim   = new Board_Simulator();
				$board_ok = count( $shaped ) === (int) $row['tile_count'] && count( $shaped ) === count( (array) $tiles );
				$shaped_count = count( $shaped );
				for ( $i = 0; $board_ok && $i < $shaped_count; $i++ ) {
					$board_ok = isset( $shaped[ $i ] );
				}
				$board_ok = $board_ok && hash_equals( (string) $row['snapshot_hash'], $sim->snapshot_hash( $shaped, $rules ) );
			}
		}

		$checks = array(
			'new_tables_16'      => 16 === (int) $data['new_tables'],
			'old_tables_gone'    => 0 === (int) $data['old_tables'],
			'option_count'       => count( Settings::DEFAULTS ) === (int) $data['new_option_keys'],
			'campaign'           => (int) $data['campaign_id'] > 0,
			'snapshot'           => (int) $data['snapshot_id'] > 0 && '' !== (string) $data['snapshot_hash'],
			'snapshot_pools'     => (int) $data['pool_items']['wheel'] > 0 || (int) $data['pool_items']['scratch'] > 0,
			'board_tiles'        => $board > 0,
			'board_key_main'     => $board_ok,
			'cron'               => (bool) $data['cron'],
		);

		return array( 'pass' => ! in_array( false, $checks, true ), 'checks' => $checks );
	}
}
