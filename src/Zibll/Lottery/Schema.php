<?php
/**
 * Lottery schema gateway: table names, install and upgrade checks.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery;

use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Maps stable lottery keys to WordPress table names and installs the schema.
 *
 * The prefix is injected so the gateway stays testable without a database
 * connection; the composition root passes $wpdb->prefix.
 */
final class Schema {

	/**
	 * Schema version carried over from zibll-site-enhance 2.66.1.
	 */
	public const VERSION = '2.7.0';

	/**
	 * Number of budget counter shards per campaign/period/asset.
	 */
	public const BUDGET_SHARDS = 8;

	/**
	 * Option storing the installed schema version.
	 */
	public const VERSION_OPTION = 'sakura_lottery_schema_version';

	/**
	 * Short-lived flag set after lifecycle checks pass.
	 */
	public const READY_TRANSIENT = 'sakura_lottery_runtime_ready';

	/**
	 * Seconds the runtime-ready flag stays valid.
	 */
	public const READY_TTL = 300;

	/**
	 * Option storing the last failed install timestamp.
	 */
	public const ERROR_OPTION = 'sakura_lottery_schema_error';

	/**
	 * Stable key => table suffix. Keys never change; suffixes mirror the old names.
	 */
	public const TABLES = array(
		'requests'              => 'requests',
		'daily'                 => 'daily',
		'claims'                => 'claims',
		'audit'                 => 'audit',
		'states'                => 'states',
		'campaigns'             => 'campaigns',
		'prize_catalog'         => 'prize_catalog',
		'pools'                 => 'pools',
		'inventory_buckets'     => 'inventory_buckets',
		'pool_items'            => 'pool_items',
		'probability_snapshots' => 'probability_snapshots',
		'budget_counters'       => 'budget_counters',
		'grants'                => 'grants',
		'request_events'        => 'request_events',
		'boards'                => 'boards',
		'board_tiles'           => 'board_tiles',
	);

	/**
	 * Table prefix, usually $wpdb->prefix.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Store the prefix only; no IO in the constructor.
	 *
	 * @param string $prefix Table prefix such as "wp_".
	 */
	public function __construct( string $prefix ) {
		$this->prefix = $prefix;
	}

	/**
	 * Full table name for one stable key.
	 *
	 * @param string $key One of self::TABLES.
	 * @return string
	 * @throws InvalidArgumentException When the key is unknown.
	 */
	public function table( string $key ): string {
		if ( ! isset( self::TABLES[ $key ] ) ) {
			throw new InvalidArgumentException( 'Unknown lottery table key: ' . $key ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Key comes from the closed self::TABLES allowlist.
		}

		return $this->prefix . 'sakura_lottery_' . self::TABLES[ $key ];
	}

	/**
	 * All table names keyed by stable key, in declaration order.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		$tables = array();

		foreach ( self::TABLES as $key => $suffix ) {
			$tables[ $key ] = $this->table( $key );
		}

		return $tables;
	}

	/**
	 * Schema version for upgrade checks.
	 *
	 * @return string
	 */
	public function version(): string {
		return self::VERSION;
	}

	/**
	 * Install or upgrade the 16 tables with dbDelta.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 * @return bool True when every table exists afterwards.
	 * @throws LogicException When dbDelta cannot be loaded.
	 */
	public function install( \wpdb $wpdb ): bool {
		if ( $this->cutover_pending( $wpdb ) ) {
			return false;
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			$upgrade = defined( 'ABSPATH' ) ? ABSPATH . 'wp-admin/includes/upgrade.php' : '';
			if ( '' === $upgrade || ! is_readable( $upgrade ) ) {
				throw new LogicException( 'dbDelta is not available.' );
			}
			require_once $upgrade;
		}

		$charset = (string) $wpdb->get_charset_collate();
		foreach ( $this->inline_schema( $charset ) as $statement ) {
			dbDelta( $statement );
		}

		if ( ! $this->install_engine_schema( $wpdb, $charset ) ) {
			update_option( self::ERROR_OPTION, current_time( 'mysql' ), false );
			return false;
		}

		update_option( self::VERSION_OPTION, self::VERSION, false );
		delete_option( self::ERROR_OPTION );

		return true;
	}

	/**
	 * Run install only when the stored schema version is behind.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 * @return bool
	 */
	public function maybe_install( \wpdb $wpdb ): bool {
		// The marker alone is not proof: an interrupted uninstall/rollback can leave
		// the option behind while the tables are gone. Verify the real tables.
		if ( self::VERSION === (string) get_option( self::VERSION_OPTION, '' ) && $this->tables_exist( $wpdb ) ) {
			return true;
		}

		return $this->install( $wpdb );
	}

	/**
	 * Whether the lifecycle recently verified the full schema.
	 *
	 * @return bool
	 */
	public static function runtime_ready(): bool {
		if ( ! function_exists( 'get_transient' ) ) {
			return false;
		}

		return '1' === (string) get_transient( self::READY_TRANSIENT );
	}

	/**
	 * Whether the legacy tables are still present while the new schema is incomplete.
	 *
	 * During cutover the plugin may be activated (or wp-admin visited) before the
	 * atomic RENAME. Creating empty new tables at that moment makes the RENAME
	 * fail, so installation must hold until the operator has renamed the tables.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 * @return bool
	 */
	public function cutover_pending( \wpdb $wpdb ): bool {
		$legacy = $this->prefix . 'zse_lottery_requests';
		$exists = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=%s', $legacy ) );

		return $exists === $legacy && ! $this->tables_exist( $wpdb );
	}

	/**
	 * Are all 16 tables actually present?
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 * @return bool
	 */
	private function tables_exist( \wpdb $wpdb ): bool {
		$tables = array_values( $this->tables() );
		if ( ! $tables ) {
			return false;
		}

		$placeholders = implode( ',', array_fill( 0, count( $tables ), '%s' ) );
		$count        = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are generated from a fixed table list.
				...$tables
			)
		);

		return $count === count( $tables );
	}

	/**
	 * Five tables historically created inline by the legacy DB class.
	 *
	 * @param string $charset Charset/collation clause.
	 * @return array<int,string>
	 */
	private function inline_schema( string $charset ): array {
		$requests = $this->table( 'requests' );
		$daily    = $this->table( 'daily' );
		$claims   = $this->table( 'claims' );
		$audit    = $this->table( 'audit' );
		$states   = $this->table( 'states' );

		return array(
			"CREATE TABLE {$requests} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            request_uuid char(36) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            game varchar(20) NOT NULL,
            prize_id bigint(20) unsigned NULL,
            prize_name varchar(190) NOT NULL DEFAULT '',
            prize_type varchar(32) NOT NULL DEFAULT '',
            prize_value decimal(20,2) NOT NULL DEFAULT 0,
            prize_payload longtext NULL,
            cost_type varchar(20) NOT NULL DEFAULT 'none',
            cost_amount decimal(20,2) NOT NULL DEFAULT 0,
            cost_status varchar(24) NOT NULL DEFAULT 'none',
            award_status varchar(32) NOT NULL DEFAULT 'processing',
            error_message varchar(255) NOT NULL DEFAULT '',
            dice_value tinyint(3) unsigned NULL,
            board_position smallint(5) unsigned NULL,
            board_laps int(10) unsigned NULL,
            board_id bigint(20) unsigned NULL,
            campaign_id bigint(20) unsigned NULL,
            snapshot_id bigint(20) unsigned NULL,
            pool_id bigint(20) unsigned NULL,
            pool_item_id bigint(20) unsigned NULL,
            prize_catalog_id bigint(20) unsigned NULL,
            request_status varchar(24) NOT NULL DEFAULT 'pending',
            fulfillment_status varchar(24) NOT NULL DEFAULT 'none',
            rng_method varchar(48) NOT NULL DEFAULT '',
            rng_nonce varchar(100) NOT NULL DEFAULT '',
            rng_commit char(64) NOT NULL DEFAULT '',
            rng_proof longtext NULL,
            pity_before int(10) unsigned NULL,
            pity_after int(10) unsigned NULL,
            guarantee_before varchar(32) NOT NULL DEFAULT '',
            guarantee_after varchar(32) NOT NULL DEFAULT '',
            admission_hash char(64) NOT NULL DEFAULT '',
            result_json longtext NULL,
            asset_points bigint(20) NULL,
            asset_balance decimal(20,2) NULL,
            admitted_at datetime NULL,
            settled_at datetime NULL,
            ip_hash char(64) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY request_uuid (request_uuid),
            KEY user_created (user_id, created_at),
            KEY user_award_created (user_id, award_status, created_at),
            KEY user_type_status (user_id, prize_type, award_status),
            KEY user_prize (user_id, prize_id, award_status),
            KEY game_created (game, created_at),
            KEY award_status (award_status),
            KEY award_created (award_status, created_at),
            KEY request_status_created (request_status, created_at),
            KEY campaign_status_created (campaign_id, request_status, created_at),
            KEY snapshot_game (snapshot_id, game),
            KEY created_id (created_at, id)
        ) ENGINE=InnoDB {$charset};",
			"CREATE TABLE {$daily} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            usage_date date NOT NULL,
            game varchar(20) NOT NULL,
            free_used int(10) unsigned NOT NULL DEFAULT 0,
            paid_used int(10) unsigned NOT NULL DEFAULT 0,
            total_used int(10) unsigned NOT NULL DEFAULT 0,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY user_day_game (user_id, usage_date, game),
            KEY usage_date (usage_date)
        ) ENGINE=InnoDB {$charset};",
			"CREATE TABLE {$claims} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            request_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            claim_data longtext NOT NULL,
            claim_status varchar(24) NOT NULL DEFAULT 'submitted',
            tracking_data longtext NULL,
            submitted_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY request_id (request_id),
            KEY user_status (user_id, claim_status)
        ) ENGINE=InnoDB {$charset};",
			"CREATE TABLE {$audit} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            request_uuid char(36) NOT NULL DEFAULT '',
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            event_type varchar(48) NOT NULL,
            event_status varchar(24) NOT NULL,
            message varchar(255) NOT NULL DEFAULT '',
            context longtext NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY request_uuid (request_uuid),
            KEY user_created (user_id, created_at),
            KEY event_status (event_status, created_at),
            KEY event_type_created (event_type, created_at),
            KEY created_id (created_at, id)
        ) ENGINE=InnoDB {$charset};",
			"CREATE TABLE {$states} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            game varchar(20) NOT NULL,
            state_data longtext NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY user_game (user_id, game)
        ) ENGINE=InnoDB {$charset};",
		);
	}

	/**
	 * Eleven tables shipped as reviewed SQL.
	 *
	 * @param \wpdb  $wpdb    Database handle.
	 * @param string $charset Charset/collation clause.
	 * @return bool
	 */
	private function install_engine_schema( \wpdb $wpdb, string $charset ): bool {
		$file = __DIR__ . '/schema-engine.sql';
		$sql  = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reviewed local plugin SQL, never a URL.
		if ( false === $sql ) {
			return false;
		}

		$sql = str_replace( '{{prefix}}', $this->prefix, $sql );
		$sql = preg_replace( '/ENGINE=InnoDB DEFAULT CHARSET=utf8mb4/i', 'ENGINE=InnoDB ' . $charset, $sql );
		if ( ! is_string( $sql ) || 11 !== preg_match_all( '/CREATE TABLE\s+.+?;/is', $sql, $matches ) ) {
			return false;
		}

		foreach ( $matches[0] as $statement ) {
			dbDelta( trim( $statement ) );
		}

		if ( ! $this->ensure_budget_indexes( $wpdb ) ) {
			return false;
		}

		// The five inline tables are created before this method; earlier code
		// only verified the eleven SQL-file tables, so a partial first batch was
		// reported as a successful install. Verify the complete schema.
		return $this->tables_exist( $wpdb );
	}

	/**
	 * Replace the legacy three-column budget unique key with the shard key.
	 *
	 * dbDelta can add the column and new key, but it does not reliably drop the
	 * old unique key. If that key stays, every shard after 0 becomes a duplicate
	 * for the same campaign/period/asset.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 * @return bool
	 */
	private function ensure_budget_indexes( \wpdb $wpdb ): bool {
		$table = $this->table( 'budget_counters' );
		$rows  = $wpdb->get_results( "SHOW INDEX FROM `{$table}`" );
		if ( ! is_array( $rows ) ) {
			return false;
		}

		$names = array();
		foreach ( $rows as $row ) {
			if ( isset( $row->{'Key_name'} ) ) {
				$names[ (string) $row->{'Key_name'} ] = true;
			}
		}

		if ( isset( $names['campaign_period_asset'] ) ) {
			$dropped = $wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `campaign_period_asset`" );
			if ( false === $dropped ) {
				return false;
			}
			unset( $names['campaign_period_asset'] );
		}

		if ( ! isset( $names['campaign_period_asset_shard'] ) ) {
			$added = $wpdb->query( "ALTER TABLE `{$table}` ADD UNIQUE KEY `campaign_period_asset_shard` (campaign_id,period_key,asset_type,shard)" );
			if ( false === $added ) {
				return false;
			}
		}

		return true;
	}
}
