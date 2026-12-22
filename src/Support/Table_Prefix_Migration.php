<?php
/**
 * One-time migration from the legacy table prefixes to `{prefix}sakura_*`.
 *
 * The mapping is derived from the schema owners so it can never drift from
 * the names the code actually queries: with the legacy switch on, each class
 * returns its old name; with it off, its canonical name.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Atomically renames every existing legacy table when the plugin upgrades.
 */
final class Table_Prefix_Migration {

	/**
	 * Transient recording the last failed migration for diagnostics.
	 */
	public const ERROR_TRANSIENT = 'sakura_imgopt_table_prefix_error';

	/**
	 * Run the migration if this site still has legacy tables.
	 *
	 * Existing tables are renamed in one atomic RENAME TABLE statement after
	 * checking the complete target set: a pre-existing canonical table is a
	 * conflict, not something to overwrite. A site with no legacy tables is
	 * marked migrated so a fresh install never revisits this check.
	 *
	 * @return bool True when canonical names may be used.
	 */
	public static function run(): bool {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return false;
		}

		if ( Table_Prefix::migrated() ) {
			Table_Prefix::reset();
			return true;
		}

		$pairs = self::pairs();
		if ( array() === $pairs ) {
			Table_Prefix::set_legacy( false );
			return false;
		}

		$renames = array();

		foreach ( $pairs as $old => $new ) {
			$has_old = self::exists( $wpdb, $old );
			if ( null === $has_old ) {
				return self::fail( (string) $wpdb->last_error );
			}

			$has_new = self::exists( $wpdb, $new );
			if ( null === $has_new ) {
				return self::fail( (string) $wpdb->last_error );
			}

			if ( $has_old && $has_new ) {
				return self::fail( sprintf( 'Both %1$s and %2$s exist.', $old, $new ) );
			}

			if ( $has_old ) {
				$renames[ $old ] = $new;
			}
		}

		if ( array() === $renames ) {
			// Fresh site or a marker that was lost after the rename. The
			// canonical schema installers create whatever is missing.
			update_option( Table_Prefix::MIGRATION_OPTION, Table_Prefix::MIGRATION_VERSION, true );
			delete_transient( self::ERROR_TRANSIENT );
			Table_Prefix::reset();
			return true;
		}

		$parts = array();
		foreach ( $renames as $old => $new ) {
			$parts[] = '`' . self::identifier( $old ) . '` TO `' . self::identifier( $new ) . '`';
		}

		$result = $wpdb->query( 'RENAME TABLE ' . implode( ', ', $parts ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed table names from the schema owners, no user input.

		if ( false === $result || '' !== (string) $wpdb->last_error ) {
			return self::fail( '' !== (string) $wpdb->last_error ? (string) $wpdb->last_error : 'RENAME TABLE failed.' );
		}

		update_option( Table_Prefix::MIGRATION_OPTION, Table_Prefix::MIGRATION_VERSION, true );
		delete_transient( self::ERROR_TRANSIENT );
		Table_Prefix::reset();

		return true;
	}

	/**
	 * Legacy name => canonical name for every current plugin table.
	 *
	 * @return array<string,string>
	 */
	public static function pairs(): array {
		$previous = Table_Prefix::legacy();

		try {
			Table_Prefix::set_legacy( true );
			$old = self::names();
			Table_Prefix::set_legacy( false );
			$new = self::names();
		} finally {
			Table_Prefix::set_legacy( $previous );
		}

		$pairs = array();
		foreach ( $new as $key => $name ) {
			if ( isset( $old[ $key ] ) && $old[ $key ] !== $name ) {
				$pairs[ $old[ $key ] ] = $name;
			}
		}

		return $pairs;
	}

	/**
	 * Names of all 41 current plugin tables, keyed by schema owner.
	 *
	 * @return array<string,string>
	 */
	private static function names(): array {
		$names = array();

		foreach ( array( 'index', 'scans', 'counts', 'jobs', 'events', 'operations' ) as $name ) {
			$names[ 'sync:' . $name ] = \Sakura\ImageOptimizer\Sync\Schema::table( $name );
		}

		foreach ( \Nboke\UserFiles\Schema::tables() as $name ) {
			$names[ 'userfiles:' . $name ] = \Nboke\UserFiles\Schema::table( $name );
		}

		$names['s3:upload_events'] = \Sakura\ImageOptimizer\S3\Upload_Metrics::table_name();
		$names['s3:deletes']       = \Sakura\ImageOptimizer\S3\Delete_Jobs::table_name();
		$names['s3:url_rewrites']  = \Sakura\ImageOptimizer\S3\Url_Rewrite_Repository::table_name();

		return $names;
	}

	/**
	 * Whether one physical table is present.
	 *
	 * @param \wpdb  $wpdb  Database handle.
	 * @param string $table Table name.
	 * @return bool|null Null when the probe itself failed.
	 */
	private static function exists( $wpdb, string $table ): ?bool {
		$table = self::identifier( $table );
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}

		return $table === (string) $found;
	}

	/**
	 * Strip backticks from a table name before quoting it.
	 */
	private static function identifier( string $name ): string {
		return str_replace( '`', '', $name );
	}

	/**
	 * Keep the legacy names addressable and remember why migration stopped.
	 *
	 * @param string $message Failure detail.
	 */
	private static function fail( string $message ): bool {
		Table_Prefix::set_legacy( true );
		set_transient(
			self::ERROR_TRANSIENT,
			array(
				'message' => $message,
				'time'    => time(),
			),
			DAY_IN_SECONDS
		);
		do_action( 'sakura_imgopt_table_prefix_migration_failed', $message );

		return false;
	}
}
