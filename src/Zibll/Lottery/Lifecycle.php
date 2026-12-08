<?php
/**
 * Lottery activation, deactivation and uninstall lifecycle.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery;

use Sakura\ImageOptimizer\Zibll\Lottery\Services\Board_Service;

/**
 * Owns the lottery schema, default option and grant-worker cron.
 */
final class Lifecycle {

	/**
	 * Grant worker hook.
	 */
	public const CRON_HOOK = 'sakura_lottery_process_grants';

	/**
	 * Run on plugin activation.
	 *
	 * @return void
	 */
	public static function activate(): void {
		global $wpdb;

		delete_transient( Schema::READY_TRANSIENT );

		self::migrate_settings();

		$schema = new Schema( $wpdb->prefix );
		if ( ! $schema->maybe_install( $wpdb ) ) {
			// Pre-cutover hold: the legacy tables still exist and RENAME has not run.
			return;
		}

		if ( false === get_option( Settings::OPTION, false ) ) {
			add_option( Settings::OPTION, Settings::DEFAULTS, '', false );
		}

		self::ensure_campaign( $wpdb, $schema );
		Board_Service::flush_cached();
		self::schedule();
		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}

		set_transient( Schema::READY_TRANSIENT, '1', Schema::READY_TTL );
	}

	/**
	 * Cheap repair path for beta sites whose version never moved.
	 *
	 * @return void
	 */
	public static function maybe_install(): void {
		global $wpdb;

		if ( Schema::runtime_ready() ) {
			return;
		}

		$schema = new Schema( $wpdb->prefix );
		if ( ! $schema->maybe_install( $wpdb ) ) {
			return;
		}

		if ( false === get_option( Settings::OPTION, false ) ) {
			add_option( Settings::OPTION, Settings::DEFAULTS, '', false );
		}

		self::ensure_campaign( $wpdb, $schema );
		Board_Service::flush_cached();
		self::schedule();
		set_transient( Schema::READY_TRANSIENT, '1', Schema::READY_TTL );
	}

	/**
	 * Clear the worker cron on deactivation.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_unschedule_hook( self::CRON_HOOK );
	}

	/**
	 * Options that only describe this plugin's own bookkeeping.
	 *
	 * They are meaningless (and misleading) after the plugin is gone, so they
	 * are removed even when the owner asked to keep the actual data.
	 *
	 * @return array<int,string>
	 */
	public static function derived_options(): array {
		return array(
			Schema::ERROR_OPTION,
			Frontend\Page::LEGACY_ROUTE_OPTION,
		);
	}

	/**
	 * Short-lived flags that carry no data worth keeping across an uninstall.
	 *
	 * Fixed names are deleted through the API because an external object cache
	 * keeps them out of the options table, where the generic prefix sweep in
	 * Uninstaller cannot see them.
	 *
	 * @return array<int,string>
	 */
	public static function ephemeral_transients(): array {
		return array(
			Schema::READY_TRANSIENT,
			Frontend\Page::MISS_TRANSIENT,
			'sakura_lottery_innodb_ok',
			'sakura_lottery_economics_report',
		);
	}

	/**
	 * Uninstall path. Data is kept unless the owner opted in.
	 *
	 * Ephemeral and derived state always goes; only the opt-in branch removes
	 * tables, settings and the page pointer. Tables are dropped by iterating
	 * `Schema::tables()`, so a table added to `Schema::TABLES` is covered
	 * without touching this method.
	 *
	 * @param bool $delete_data Whether the owner asked to delete lottery data.
	 * @return void
	 */
	public static function uninstall( bool $delete_data ): void {
		self::deactivate();

		foreach ( self::ephemeral_transients() as $transient ) {
			delete_transient( $transient );
		}

		foreach ( self::derived_options() as $option ) {
			delete_option( $option );
		}

		Board_Service::flush_cached();
		self::delete_budget_shard_pins();

		if ( ! $delete_data ) {
			return;
		}

		global $wpdb;

		$schema = new Schema( $wpdb->prefix );
		foreach ( $schema->tables() as $name ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$name}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- Fixed table names from Schema.
		}

		delete_option( Settings::OPTION );
		delete_option( Schema::VERSION_OPTION );
		Frontend\Page::forget();
	}

	/**
	 * Remove the per-campaign/period shard-count pins.
	 *
	 * `Budgets::period_shards()` writes one option per campaign/period/asset to
	 * freeze the shard layout for that period. They are derived state, not user
	 * data, so they go even when the owner keeps the tables.
	 *
	 * @return void
	 */
	private static function delete_budget_shard_pins(): void {
		global $wpdb;

		if ( ! isset( $wpdb->options ) ) {
			return;
		}

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'sakura_lottery_budget_shards_' ) . '%'
			)
		);
	}

	/**
	 * Schedule the hourly grant worker.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Fold the retired 开始时间 / 结束时间 keys into one activity window.
	 *
	 * 1.31.4-beta-136 replaced the two independent settings with a single
	 * lottery_window parameter so the pair can no longer be saved half at a
	 * time. The upgrade routine reads the stored pair once, writes the window
	 * and persists the sanitized option, which drops the retired keys — there
	 * is no compatibility reader, so this must run before anything else reads
	 * the window. It is idempotent: no legacy keys means no write.
	 *
	 * @return bool True when the option was rewritten.
	 */
	public static function migrate_settings(): bool {
		$stored = get_option( Settings::OPTION, array() );

		if ( ! is_array( $stored ) || ( ! array_key_exists( 'lottery_start_at', $stored ) && ! array_key_exists( 'lottery_end_at', $stored ) ) ) {
			return false;
		}

		$window = array(
			'start' => (string) ( $stored['lottery_start_at'] ?? '' ),
			'end'   => (string) ( $stored['lottery_end_at'] ?? '' ),
		);

		// A window written after the upgrade wins over the retired pair; fill
		// only the sides it left empty so no already-saved value is discarded.
		if ( isset( $stored[ Settings::WINDOW_KEY ] ) && is_array( $stored[ Settings::WINDOW_KEY ] ) ) {
			$current = $stored[ Settings::WINDOW_KEY ];
			if ( '' !== (string) ( $current['start'] ?? '' ) ) {
				$window['start'] = (string) $current['start'];
			}
			if ( '' !== (string) ( $current['end'] ?? '' ) ) {
				$window['end'] = (string) $current['end'];
			}
		}

		$clean = Settings::sanitize(
			array_merge(
				$stored,
				array( Settings::WINDOW_KEY => $window )
			)
		);

		update_option( Settings::OPTION, $clean, false );

		return true;
	}

	/**
	 * Create the main campaign and empty wheel/scratch pools once.
	 *
	 * @param \wpdb  $wpdb   Database.
	 * @param Schema $schema Table gateway.
	 * @return void
	 */
	private static function ensure_campaign( \wpdb $wpdb, Schema $schema ): void {
		$campaigns = $schema->table( 'campaigns' );
		$existing  = (int) $wpdb->get_var( "SELECT id FROM {$campaigns} WHERE campaign_key='main' LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name.
		$now       = current_time( 'mysql' );

		if ( $existing < 1 ) {
			$wpdb->insert(
				$campaigns,
				array(
					'campaign_key' => 'main',
					'name'         => 'main',
					'status'       => 'active',
					'created_at'   => $now,
					'updated_at'   => $now,
				)
			);
			$existing = (int) $wpdb->insert_id;
		}

		$pools = $schema->table( 'pools' );
		foreach ( array( 'wheel', 'scratch' ) as $game ) {
			$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$pools} WHERE campaign_id=%d AND game=%s AND purpose='main' LIMIT 1", $existing, $game ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name.
			if ( $found < 1 ) {
				$wpdb->insert(
					$pools,
					array(
						'campaign_id' => $existing,
						'pool_key'    => $game . '_main',
						'name'        => ucfirst( $game ),
						'game'        => $game,
						'purpose'     => 'main',
						'status'      => 1,
						'created_at'  => $now,
						'updated_at'  => $now,
					)
				);
			}
		}
	}
}
