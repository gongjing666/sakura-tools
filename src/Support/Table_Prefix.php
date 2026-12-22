<?php
/**
 * Current physical table-prefix decision.
 *
 * Table names are owned by each domain's schema class; this flag only chooses
 * between the pre-migration names and the unified `{prefix}sakura_*` names
 * while the one-time migration is in flight or after it fails.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Runtime switch for the table-prefix migration.
 */
final class Table_Prefix {

	/**
	 * Option recording that the one-time table rename completed.
	 */
	public const MIGRATION_OPTION = 'sakura_imgopt_table_prefix_version';

	/**
	 * Current migration marker value.
	 */
	public const MIGRATION_VERSION = '1';

	/**
	 * Whether this request must use the pre-migration table names.
	 *
	 * Defaults to false so a fresh install and unit tests see the canonical
	 * names; the boot migration turns it on only when a legacy table set must
	 * remain addressable.
	 *
	 * @var bool
	 */
	private static bool $legacy = false;

	/**
	 * Whether table access should use the legacy names for this request.
	 */
	public static function legacy(): bool {
		return self::$legacy;
	}

	/**
	 * Set the runtime table-name mode.
	 *
	 * @param bool $legacy Whether to use the old names.
	 */
	public static function set_legacy( bool $legacy ): void {
		self::$legacy = $legacy;
	}

	/**
	 * Whether the one-time table rename has completed on this site.
	 */
	public static function migrated(): bool {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}

		return self::MIGRATION_VERSION === (string) get_option( self::MIGRATION_OPTION, '' );
	}

	/**
	 * Reset the runtime mode (used by tests and the migration).
	 */
	public static function reset(): void {
		self::$legacy = false;
	}
}
