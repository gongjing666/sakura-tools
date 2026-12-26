<?php
/**
 * Regression coverage for the derived-suffix filters in Attachment_Adopter.
 *
 * `object_key` is varbinary. MySQL 8.0.22+ implements REGEXP as regexp_like(),
 * which refuses a binary subject combined with a non-binary pattern
 * ("Character set 'binary' cannot be used in conjunction with
 * 'utf8mb4_unicode_520_ci' in call to regexp_like"). The statement failed,
 * count_missing() returned 0 and the sync screen silently reported no missing
 * media. These tests pin the cast that keeps both sides binary, and scan the
 * source tree so the same shape cannot return on another varbinary column.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\S3\Bucket_Identity;
use Sakura\ImageOptimizer\S3\Options;
use Sakura\ImageOptimizer\Sync\Attachment_Adopter;

require_once dirname( __DIR__ ) . '/src/S3/Bucket_Identity.php';
require_once dirname( __DIR__ ) . '/src/Sync/Attachment_Adopter.php';

/**
 * $wpdb double that records the statements Attachment_Adopter prepares.
 */
final class AttachmentAdopterDatabase {

	public string $prefix = 't_';

	public string $postmeta = 't_postmeta';

	/** @var array<int,array{sql:string,args:array<int,mixed>}> */
	public array $prepared = array();

	/** @var array<int,string> */
	public array $queries = array();

	/** @var array<int,mixed> */
	public array $col = array();

	/** @var mixed */
	public $var = '0';

	/**
	 * Record the statement and its bound values; placeholders stay in place.
	 *
	 * @param string $query Query with placeholders.
	 * @param mixed  ...$args Bound values.
	 */
	public function prepare( $query, ...$args ): string {
		$this->prepared[] = array( 'sql' => (string) $query, 'args' => $args );
		return (string) $query;
	}

	/**
	 * @param string $query Prepared statement.
	 * @param int    $x     Column index.
	 * @return array<int,mixed>
	 */
	public function get_col( $query, $x = 0 ) {
		$this->queries[] = (string) $query;
		return $this->col;
	}

	/**
	 * @param string $query Prepared statement.
	 * @param int    $x     Column index.
	 * @param int    $y     Row index.
	 * @return mixed
	 */
	public function get_var( $query, $x = 0, $y = 0 ) {
		$this->queries[] = (string) $query;
		return $this->var;
	}
}

final class AttachmentAdopterQueryTest extends TestCase {

	/**
	 * Derived-suffix patterns, in the order both statements bind them.
	 */
	private const PATTERNS = array(
		'-(scaled|rotated)[.][A-Za-z0-9]+$',
		'-[0-9]+x[0-9]+[.][A-Za-z0-9]+$',
		'-e[0-9]{10,}[.][A-Za-z0-9]+$',
	);

	/** @var object|null */
	private $previous_wpdb;

	/** @var mixed */
	private $previous_options;

	private AttachmentAdopterDatabase $db;

	protected function setUp(): void {
		$this->previous_wpdb    = $GLOBALS['wpdb'] ?? null;
		$this->previous_options = $GLOBALS['sakura_test_options'] ?? null;

		$this->db        = new AttachmentAdopterDatabase();
		$GLOBALS['wpdb'] = $this->db;

		$GLOBALS['sakura_test_options'] = array(
			Options::OPTION => array(
				'enabled'           => 'true',
				'provider'          => 'bitiful',
				'bucket'            => 'example',
				'endpoint'          => 'https://s3.bitiful.net',
				'upload_path'       => 'wp-content/uploads',
				'active_profile_id' => 'prof_live',
				'profiles'          => array(
					'prof_live' => array(
						'id'       => 'prof_live',
						'provider' => 'bitiful',
						'bucket'   => 'example',
					),
				),
			),
		);
	}

	protected function tearDown(): void {
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}

		$GLOBALS['sakura_test_options'] = $this->previous_options;
	}

	/**
	 * Every pattern must be cast, or MySQL rejects the whole statement.
	 */
	public function test_count_missing_casts_every_pattern_to_binary(): void {
		( new Attachment_Adopter() )->count_missing();

		$sql = $this->prepared()['sql'];
		$this->assertSame( 3, substr_count( $sql, 'i.object_key NOT REGEXP CAST(%s AS BINARY)' ) );
		$this->assertStringNotContainsString( 'NOT REGEXP %s', $sql );
	}

	/**
	 * The list query shares the predicate and must share the cast.
	 */
	public function test_missing_casts_every_pattern_to_binary(): void {
		( new Attachment_Adopter() )->missing();

		$sql = $this->prepared()['sql'];
		$this->assertSame( 3, substr_count( $sql, 'i.object_key NOT REGEXP CAST(%s AS BINARY)' ) );
		$this->assertStringNotContainsString( 'NOT REGEXP %s', $sql );
	}

	/**
	 * Patterns stay bound values, and every placeholder has one argument.
	 */
	public function test_patterns_stay_bound_values(): void {
		$adopter = new Attachment_Adopter();

		$adopter->missing( 25 );
		$missing = $this->prepared();
		$this->assertSame( self::PATTERNS, array_slice( $missing['args'], -4, 3 ) );
		$this->assertSame( 25, $missing['args'][7] );
		$this->assertSame( $this->placeholders( $missing['sql'] ), count( $missing['args'] ) );

		$adopter->count_missing();
		$count = $this->db->prepared[1];
		$this->assertSame( self::PATTERNS, array_slice( $count['args'], -3 ) );
		$this->assertSame( $this->placeholders( $count['sql'] ), count( $count['args'] ) );
	}

	/**
	 * The cast is the only change: bucket, local-only rows, prefix and join stay.
	 */
	public function test_filters_and_join_are_unchanged(): void {
		( new Attachment_Adopter() )->missing();

		$entry = $this->prepared();
		$sql   = $entry['sql'];
		$args  = $entry['args'];

		$this->assertStringContainsString( "FROM {$this->db->prefix}sakura_sync_index i", $sql );
		$this->assertStringContainsString( "LEFT JOIN {$this->db->postmeta} pm ON pm.meta_key='_wp_attached_file' AND pm.meta_value=SUBSTRING(i.object_key, %d)", $sql );
		$this->assertStringContainsString( 'WHERE i.target_hash=%s AND i.seen_local=1 AND i.object_key LIKE %s AND pm.post_id IS NULL', $sql );
		$this->assertStringContainsString( 'ORDER BY i.object_key ASC LIMIT %d', $sql );
		$this->assertSame( array( 20, 20 ), array_slice( $args, 0, 2 ) );
		$this->assertSame( $this->bucket(), $args[2] );
		$this->assertSame( 'wp-content/uploads/%', $args[3] );
	}

	/**
	 * Rows come back as uploads-relative strings.
	 */
	public function test_missing_returns_keys_as_strings(): void {
		$this->db->col = array( '2026/01/a.webp', 42 );

		$this->assertSame( array( '2026/01/a.webp', '42' ), ( new Attachment_Adopter() )->missing() );
	}

	/**
	 * The count is an integer, whatever the driver hands back.
	 */
	public function test_count_missing_returns_an_integer(): void {
		$this->db->var = '4';

		$this->assertSame( 4, ( new Attachment_Adopter() )->count_missing() );
	}

	/**
	 * Without an active bucket there is nothing to count and nothing to query.
	 */
	public function test_no_active_bucket_skips_the_query(): void {
		$GLOBALS['sakura_test_options'] = array( Options::OPTION => array() );

		$adopter = new Attachment_Adopter();
		$this->assertSame( array(), $adopter->missing() );
		$this->assertSame( 0, $adopter->count_missing() );
		$this->assertSame( array(), $this->db->prepared );
	}

	/**
	 * No varbinary column anywhere in the plugin may be matched by a pattern
	 * that is still text.
	 */
	public function test_no_varbinary_column_is_matched_with_a_text_pattern(): void {
		$files = $this->plugin_files();
		$this->assertContains( 'src/Sync/Attachment_Adopter.php', $files );

		$hits = array();
		foreach ( $files as $file ) {
			$code = (string) file_get_contents( dirname( __DIR__ ) . '/' . $file );
			// Only a file that names a regular-expression operator can hold the
			// shape; skipping the rest keeps the scan's memory flat.
			if ( false === stripos( $code, 'REGEXP' ) && false === stripos( $code, 'RLIKE' ) ) {
				continue;
			}
			foreach ( $this->unsafe_usages( $file, $code ) as $hit ) {
				$hits[] = $hit;
			}
		}

		$this->assertSame( array(), $hits );
	}

	/**
	 * The guard itself: it flags the broken shape and leaves the fixed one alone.
	 */
	public function test_guard_flags_the_broken_shape(): void {
		$hits = array_merge(
			$this->unsafe_usages( 'broken', "AND i.object_key NOT REGEXP %s\nAND i.local_path REGEXP 'x'\nAND etag REGEXP '^[0-9a-f]{32}$'" ),
			$this->unsafe_usages( 'comment', "// AND i.object_key NOT REGEXP %s\n/* AND i.object_key NOT REGEXP %s */" ),
			$this->unsafe_usages( 'fixed', 'AND i.object_key NOT REGEXP CAST(%s AS BINARY)' )
		);

		$this->assertCount( 2, $hits );
		$this->assertStringStartsWith( 'broken: ', $hits[0] );
		$this->assertStringStartsWith( 'broken: ', $hits[1] );
	}

	/**
	 * The single statement prepared by the call under test.
	 *
	 * @return array{sql:string,args:array<int,mixed>}
	 */
	private function prepared(): array {
		$this->assertCount( 1, $this->db->prepared );
		return $this->db->prepared[0];
	}

	/**
	 * Placeholder count of a statement.
	 *
	 * @param string $sql Statement.
	 */
	private function placeholders( string $sql ): int {
		return substr_count( $sql, '%s' ) + substr_count( $sql, '%d' );
	}

	/**
	 * Identity of the bucket the seeded options point at.
	 */
	private function bucket(): string {
		return Bucket_Identity::from_options( new Options() )->hash();
	}

	/**
	 * Plugin PHP files, repository-relative.
	 *
	 * @return array<int,string>
	 */
	private function plugin_files(): array {
		$root  = dirname( __DIR__ );
		$files = array();

		foreach ( array( 'src', 'includes' ) as $dir ) {
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( 'php' === strtolower( $file->getExtension() ) ) {
					$files[] = str_replace( $root . '/', '', $file->getPathname() );
				}
			}
		}

		foreach ( array( 'sakura-tools.php', 'uninstall.php', 'fast-search.php' ) as $file ) {
			$files[] = $file;
		}

		sort( $files );

		return $files;
	}

	/**
	 * Places where a varbinary column is matched by a pattern that is not binary.
	 *
	 * Whole-line comments are dropped first, so only real statements are read.
	 *
	 * @param string $file Path used in the report.
	 * @param string $code PHP source.
	 * @return array<int,string>
	 */
	private function unsafe_usages( string $file, string $code ): array {
		$columns  = 'object_key_hash|object_key|local_path|scan_cursor';
		$operator = '/\b(?:' . $columns . ')\s+(?:NOT\s+)?(?:REGEXP|RLIKE)\s+(?!CAST\s*\()/i';
		$function = '/\bREGEXP_(?:LIKE|INSTR|REPLACE|SUBSTR)\s*\(\s*(?:[A-Za-z_]+\.)?(?:' . $columns . ')\b/i';

		$code = (string) preg_replace( '/^\s*(?:\/\/|#|\/\*|\*).*$/m', '', $code );

		$hits = array();
		foreach ( array( $operator, $function ) as $pattern ) {
			if ( preg_match_all( $pattern, $code, $matches ) ) {
				foreach ( $matches[0] as $match ) {
					$hits[] = $file . ': ' . preg_replace( '/\s+/', ' ', $match );
				}
			}
		}

		return $hits;
	}
}
