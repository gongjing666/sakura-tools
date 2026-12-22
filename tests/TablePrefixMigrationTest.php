<?php
/**
 * Unified table-prefix migration tests.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\S3\Delete_Jobs;
use Sakura\ImageOptimizer\S3\Upload_Metrics;
use Sakura\ImageOptimizer\S3\Url_Rewrite_Repository;
use Sakura\ImageOptimizer\Support\Table_Prefix;
use Sakura\ImageOptimizer\Support\Table_Prefix_Migration;
use Sakura\ImageOptimizer\Sync\Schema as Sync_Schema;

require_once dirname( __DIR__ ) . '/src/Support/Table_Prefix_Migration.php';
require_once dirname( __DIR__ ) . '/src/S3/Url_Rewrite_Repository.php';

/**
 * Minimal database double that answers SHOW TABLES and records RENAME TABLE.
 */
final class TablePrefixMigrationDatabase {

	/** @var string */
	public string $prefix = 'wp_';

	/** @var array<string,bool> */
	public array $tables = array();

	/** @var array<int,string> */
	public array $queries = array();

	/** @var string */
	public string $last_error = '';

	/** @var bool */
	public bool $fail_rename = false;

	/**
	 * @param string $query Query with placeholders.
	 * @param mixed  ...$args Arguments.
	 * @return string
	 */
	public function prepare( $query, ...$args ): string {
		return json_encode( array( (string) $query, $args ) );
	}

	/**
	 * @param string $text Like pattern.
	 * @return string
	 */
	public function esc_like( $text ): string {
		return addcslashes( (string) $text, '_%\\' );
	}

	/**
	 * @param string $prepared Prepared query.
	 * @return string|null
	 */
	public function get_var( $prepared ) {
		list( $query, $args ) = json_decode( (string) $prepared, true );

		if ( ! str_starts_with( (string) $query, 'SHOW TABLES LIKE' ) ) {
			return null;
		}

		$pattern = str_replace( '\\', '', (string) ( $args[0] ?? '' ) );
		$pattern = str_replace( '%', '.*', preg_quote( $pattern, '/' ) );

		foreach ( array_keys( $this->tables ) as $table ) {
			if ( 1 === preg_match( '/^' . $pattern . '$/', (string) $table ) ) {
				return (string) $table;
			}
		}

		return null;
	}

	/**
	 * @param string $sql SQL statement.
	 * @return int|false
	 */
	public function query( $sql ) {
		$this->queries[] = (string) $sql;

		if ( $this->fail_rename && str_starts_with( (string) $sql, 'RENAME TABLE' ) ) {
			$this->last_error = 'rename refused';
			return false;
		}

		if ( str_starts_with( (string) $sql, 'RENAME TABLE' ) ) {
			preg_match_all( '/`([^`]+)` TO `([^`]+)`/', (string) $sql, $matches, PREG_SET_ORDER );
			foreach ( $matches as $match ) {
				$old = $match[1];
				$new = $match[2];
				if ( isset( $this->tables[ $old ] ) ) {
					unset( $this->tables[ $old ] );
					$this->tables[ $new ] = true;
				}
			}
		}

		return 1;
	}
}

/**
 * Table names are one contract: canonical names, legacy names and the atomic
 * rename between them.
 */
final class TablePrefixMigrationTest extends TestCase {

	/** @var mixed */
	private $previous_wpdb;

	/** @var mixed */
	private $previous_options;

	/** @var mixed */
	private $previous_transients;

	private TablePrefixMigrationDatabase $db;

	protected function setUp(): void {
		$this->previous_wpdb       = $GLOBALS['wpdb'] ?? null;
		$this->previous_options    = $GLOBALS['sakura_test_options'] ?? null;
		$this->previous_transients = $GLOBALS['sakura_test_transients'] ?? null;

		$this->db                        = new TablePrefixMigrationDatabase();
		$GLOBALS['wpdb']                 = $this->db;
		$GLOBALS['sakura_test_options']  = array();
		$GLOBALS['sakura_test_transients'] = array();
		Table_Prefix::reset();
	}

	protected function tearDown(): void {
		Table_Prefix::reset();

		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}

		if ( null === $this->previous_options ) {
			unset( $GLOBALS['sakura_test_options'] );
		} else {
			$GLOBALS['sakura_test_options'] = $this->previous_options;
		}

		if ( null === $this->previous_transients ) {
			unset( $GLOBALS['sakura_test_transients'] );
		} else {
			$GLOBALS['sakura_test_transients'] = $this->previous_transients;
		}
	}

	public function test_canonical_names_cover_the_41_plugin_tables(): void {
		$names = $this->names();

		$this->assertCount( 41, $names );
		foreach ( $names as $name ) {
			$this->assertStringStartsWith( 'wp_sakura_', $name );
		}
		$this->assertSame( 'wp_sakura_sync_index', Sync_Schema::table( 'index' ) );
		$this->assertSame( 'wp_sakura_s3_upload_events', Upload_Metrics::table_name() );
		$this->assertSame( 'wp_sakura_s3_deletes', Delete_Jobs::table_name() );
		$this->assertSame( 'wp_sakura_s3_url_rewrites', Url_Rewrite_Repository::table_name() );
		$this->assertSame( 'wp_sakura_userfiles_files', \Nboke\UserFiles\Schema::table( 'files' ) );
	}

	public function test_legacy_mode_returns_the_25_pre_migration_tables(): void {
		Table_Prefix::set_legacy( true );
		$names = $this->names();
		Table_Prefix::reset();

		$this->assertCount( 41, $names );
		$pairs = Table_Prefix_Migration::pairs();
		$this->assertCount( 25, $pairs );
		$this->assertSame( 'wp_sakura_sync_index', $pairs['wp_sio_sync_index'] ?? null );
		$this->assertSame( 'wp_sakura_s3_url_rewrites', $pairs['wp_sio_url_rewrites'] ?? null );
		$this->assertSame( 'wp_sakura_userfiles_space_grants', $pairs['wp_sufm_space_grants'] ?? null );
		$this->assertArrayNotHasKey( 'wp_sakura_lottery_requests', $pairs );
	}

	public function test_existing_legacy_tables_are_renamed_atomically(): void {
		foreach ( array_keys( Table_Prefix_Migration::pairs() ) as $old ) {
			$this->db->tables[ $old ] = true;
		}

		$this->assertTrue( Table_Prefix_Migration::run() );
		$pairs = Table_Prefix_Migration::pairs();

		foreach ( $pairs as $old => $new ) {
			$this->assertArrayNotHasKey( $old, $this->db->tables );
			$this->assertArrayHasKey( $new, $this->db->tables );
		}

		$this->assertCount( 1, $this->db->queries );
		$this->assertStringStartsWith( 'RENAME TABLE', $this->db->queries[0] );
		$this->assertStringContainsString( '`wp_sio_sync_index` TO `wp_sakura_sync_index`', $this->db->queries[0] );
		$this->assertSame( Table_Prefix::MIGRATION_VERSION, $GLOBALS['sakura_test_options'][ Table_Prefix::MIGRATION_OPTION ] ?? null );
		$this->assertFalse( Table_Prefix::legacy() );
	}

	public function test_fresh_site_is_marked_migrated_without_renaming(): void {
		$this->assertTrue( Table_Prefix_Migration::run() );
		$this->assertSame( Table_Prefix::MIGRATION_VERSION, $GLOBALS['sakura_test_options'][ Table_Prefix::MIGRATION_OPTION ] ?? null );
		$this->assertSame( array(), $this->db->queries );
		$this->assertFalse( Table_Prefix::legacy() );
	}

	public function test_conflicting_old_and_new_tables_keep_legacy_names(): void {
		$this->db->tables['wp_sio_sync_index']   = true;
		$this->db->tables['wp_sakura_sync_index'] = true;

		$this->assertFalse( Table_Prefix_Migration::run() );
		$this->assertTrue( Table_Prefix::legacy() );
		$this->assertArrayNotHasKey( Table_Prefix::MIGRATION_OPTION, $GLOBALS['sakura_test_options'] );
		$this->assertSame( array(), $this->db->queries );
	}

	public function test_failed_rename_keeps_legacy_names_and_does_not_mark_migrated(): void {
		$this->db->tables['wp_sio_sync_index'] = true;
		$this->db->fail_rename                 = true;

		$this->assertFalse( Table_Prefix_Migration::run() );
		$this->assertTrue( Table_Prefix::legacy() );
		$this->assertArrayNotHasKey( Table_Prefix::MIGRATION_OPTION, $GLOBALS['sakura_test_options'] );
		$this->assertArrayHasKey( 'wp_sio_sync_index', $this->db->tables );
	}

	/**
	 * Names exposed by every schema owner under the current runtime mode.
	 *
	 * @return array<int,string>
	 */
	private function names(): array {
		$names = array();

		foreach ( array( 'index', 'scans', 'counts', 'jobs', 'events', 'operations' ) as $name ) {
			$names[] = Sync_Schema::table( $name );
		}
		foreach ( \Nboke\UserFiles\Schema::tables() as $name ) {
			$names[] = \Nboke\UserFiles\Schema::table( $name );
		}
		$names[] = Upload_Metrics::table_name();
		$names[] = Delete_Jobs::table_name();
		$names[] = Url_Rewrite_Repository::table_name();

		$lottery = new \Sakura\ImageOptimizer\Zibll\Lottery\Schema( 'wp_' );
		foreach ( $lottery->tables() as $name ) {
			$names[] = $name;
		}

		return $names;
	}
}
