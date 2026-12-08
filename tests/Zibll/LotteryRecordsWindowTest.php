<?php
/**
 * Tests for the custom time window used by the record and audit ledgers.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Admin\Datetime_Strings;
use Sakura\ImageOptimizer\Zibll\Lottery\Admin\Ledger_Strings;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Audit;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Events;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Records_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Rng_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * Records prepared queries so a list() call can be inspected.
 */
final class LotteryWindowRecordingDb implements Db {

	/**
	 * Prepared SQL and arguments.
	 *
	 * @var array<int,array{sql:string,args:array<int,mixed>}>
	 */
	public array $prepared = array();

	/**
	 * Prepare and record.
	 *
	 * @param string $query SQL.
	 * @param mixed  ...$args Args.
	 * @return string
	 */
	public function prepare( string $query, ...$args ): string {
		$this->prepared[] = array( 'sql' => $query, 'args' => $args );

		return $query;
	}

	/**
	 * Counts row.
	 *
	 * @param string $query SQL.
	 * @return object
	 */
	public function get_row( string $query ): ?object {
		return (object) array( 'total' => 0, 'anomaly' => 0, 'pending' => 0 );
	}

	/**
	 * Zero.
	 *
	 * @param string $query SQL.
	 * @return mixed
	 */
	public function get_var( string $query ) {
		return 0;
	}

	/**
	 * No rows.
	 *
	 * @param string $query SQL.
	 * @return array<int,object>
	 */
	public function get_results( string $query ): array {
		return array();
	}

	/**
	 * One affected row.
	 *
	 * @param string $query SQL.
	 * @return int
	 */
	public function query( string $query ) {
		return 1;
	}

	/**
	 * One inserted row.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $data Data.
	 * @param array<int,string>   $format Formats.
	 * @return int
	 */
	public function insert( string $table, array $data, array $format = array() ) {
		return 1;
	}

	/**
	 * One updated row.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $data Data.
	 * @param array<string,mixed> $where Where.
	 * @param array<int,string>   $format Formats.
	 * @param array<int,string>   $where_format Where formats.
	 * @return int
	 */
	public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() ) {
		return 1;
	}
}

/**
 * Covers the custom-range bounds and the shared dialog copy.
 */
final class LotteryRecordsWindowTest extends TestCase {

	/**
	 * PHP timezone before this test switched to UTC.
	 *
	 * @var string
	 */
	private string $timezone = '';

	/**
	 * WordPress runs PHP in UTC; mirror that so strtotime()/gmdate() round-trip.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->timezone = date_default_timezone_get();
		date_default_timezone_set( 'UTC' );
	}

	/**
	 * Restore the process timezone.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		date_default_timezone_set( $this->timezone );
		parent::tearDown();
	}

	/**
	 * Build a service with inert collaborators; bounds() never touches them.
	 *
	 * @return Records_Service
	 */
	private function service( ?Db $db = null ): Records_Service {
		$db = $db ?? new class() implements Db {
			/**
			 * Return the SQL untouched.
			 *
			 * @param string $query SQL.
			 * @param mixed  ...$args Args.
			 * @return string
			 */
			public function prepare( string $query, ...$args ): string {
				return $query;
			}

			/**
			 * No rows.
			 *
			 * @param string $query SQL.
			 * @return object|null
			 */
			public function get_row( string $query ): ?object {
				return null;
			}

			/**
			 * Zero.
			 *
			 * @param string $query SQL.
			 * @return mixed
			 */
			public function get_var( string $query ) {
				return 0;
			}

			/**
			 * No rows.
			 *
			 * @param string $query SQL.
			 * @return array<int,object>
			 */
			public function get_results( string $query ): array {
				return array();
			}

			/**
			 * One affected row.
			 *
			 * @param string $query SQL.
			 * @return int
			 */
			public function query( string $query ) {
				return 1;
			}

			/**
			 * One inserted row.
			 *
			 * @param string              $table Table.
			 * @param array<string,mixed> $data Data.
			 * @param array<int,string>   $format Formats.
			 * @return int
			 */
			public function insert( string $table, array $data, array $format = array() ) {
				return 1;
			}

			/**
			 * One updated row.
			 *
			 * @param string              $table Table.
			 * @param array<string,mixed> $data Data.
			 * @param array<string,mixed> $where Where.
			 * @param array<int,string>   $format Formats.
			 * @param array<int,string>   $where_format Where formats.
			 * @return int
			 */
			public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() ) {
				return 1;
			}
		};

		$schema = new Schema( 'wp_' );
		$clock  = new class() implements Clock {
			/**
			 * Fixed datetime.
			 *
			 * @return string
			 */
			public function now(): string {
				return '2026-12-01 10:00:00';
			}

			/**
			 * Fixed date.
			 *
			 * @return string
			 */
			public function today(): string {
				return '2026-12-01';
			}
		};

		return new Records_Service(
			$db,
			$schema,
			$clock,
			new Events( $db, $schema, $clock ),
			new Audit_Service( new Audit( $db, $schema ), $clock ),
			new Rng_Service( 'test-salt' )
		);
	}

	/**
	 * Call the private bounds() helper.
	 *
	 * @param string $range Range id.
	 * @param string $start Start value.
	 * @param string $end   End value.
	 * @return array{0:string|null,1:string|null}|null
	 */
	private function bounds( string $range, string $start, string $end ): ?array {
		$method = new ReflectionMethod( Records_Service::class, 'bounds' );
		$method->setAccessible( true );

		return $method->invoke( $this->service(), $range, $start, $end );
	}

	/**
	 * Date-only custom windows cover whole days; the end is exclusive.
	 *
	 * @return void
	 */
	public function test_custom_dates_cover_whole_days(): void {
		$this->assertSame(
			array( '2026-12-05 00:00:00', '2026-12-08 00:00:00' ),
			$this->bounds( 'custom', '2026-12-05', '2026-12-07' )
		);
	}

	/**
	 * Timestamps from the dialog are honoured to the minute.
	 *
	 * @return void
	 */
	public function test_custom_timestamps_are_inclusive_to_the_minute(): void {
		$this->assertSame(
			array( '2026-12-05 10:30:00', '2026-12-05 10:31:00' ),
			$this->bounds( 'custom', '2026-12-05 10:30', '2026-12-05 10:30' )
		);
	}

	/**
	 * A timestamp that carries seconds is inclusive to the second.
	 *
	 * @return void
	 */
	public function test_custom_timestamps_with_seconds_keep_second_precision(): void {
		$this->assertSame(
			array( '2026-12-05 10:30:15', '2026-12-05 10:30:16' ),
			$this->bounds( 'custom', '2026-12-05 10:30:15', '2026-12-05 10:30:15' )
		);
	}

	/**
	 * Presets keep their whole-day bounds after the custom branch was added.
	 *
	 * @return void
	 */
	public function test_presets_keep_whole_day_bounds(): void {
		$this->assertSame(
			array( '2026-11-25 00:00:00', '2026-12-02 00:00:00' ),
			$this->bounds( '7d', '', '' )
		);
		$this->assertSame(
			array( '2026-12-01 00:00:00', '2026-12-02 00:00:00' ),
			$this->bounds( 'today', '', '' )
		);
	}

	/**
	 * A side may be omitted; the caller then adds only the clause it receives.
	 *
	 * @return void
	 */
	public function test_custom_accepts_one_sided_windows(): void {
		$this->assertSame(
			array( '2026-12-05 00:00:00', null ),
			$this->bounds( 'custom', '2026-12-05', '' )
		);
		$this->assertSame(
			array( null, '2026-12-06 00:00:00' ),
			$this->bounds( 'custom', '', '2026-12-05' )
		);
	}

	/**
	 * Empty or malformed custom values mean "no constraint", not "today".
	 *
	 * @return void
	 */
	public function test_custom_without_valid_values_has_no_bounds(): void {
		$this->assertNull( $this->bounds( 'custom', '', '' ) );
		$this->assertNull( $this->bounds( 'custom', 'not-a-date', '2026-02-31' ) );
	}

	/**
	 * Reversed dates keep the old plugin's swap semantics.
	 *
	 * @return void
	 */
	public function test_custom_reversed_dates_are_swapped(): void {
		$this->assertSame(
			array( '2026-12-01 00:00:00', '2026-12-07 00:00:00' ),
			$this->bounds( 'custom', '2026-12-06', '2026-12-01' )
		);
	}

	/**
	 * A one-sided custom window only adds the clause that exists.
	 *
	 * @return void
	 */
	public function test_one_sided_custom_reaches_the_list_query(): void {
		set_transient( Schema::READY_TRANSIENT, '1' );

		try {
			$db   = new LotteryWindowRecordingDb();
			$list = $this->service( $db )->list( array( 'range' => 'custom', 'start' => '2026-12-05', 'end' => '' ) );

			$this->assertSame( 0, $list['total'] );

			$statements = implode( "\n", array_column( $db->prepared, 'sql' ) );
			$args       = array_merge( ...array_column( $db->prepared, 'args' ) );

			$this->assertStringContainsString( 'created_at>=%s', $statements );
			$this->assertStringNotContainsString( 'created_at<%s', $statements );
			$this->assertContains( '2026-12-05 00:00:00', $args );

			$db2 = new LotteryWindowRecordingDb();
			$this->service( $db2 )->list( array( 'range' => 'custom', 'start' => '', 'end' => '2026-12-07' ) );

			$statements = implode( "\n", array_column( $db2->prepared, 'sql' ) );
			$args       = array_merge( ...array_column( $db2->prepared, 'args' ) );

			$this->assertStringNotContainsString( 'created_at>=%s', $statements );
			$this->assertStringContainsString( 'created_at<%s', $statements );
			$this->assertContains( '2026-12-08 00:00:00', $args );
		} finally {
			delete_transient( Schema::READY_TRANSIENT );
		}
	}

	/**
	 * The cancelled status offered by the page is accepted by the query.
	 *
	 * @return void
	 */
	public function test_cancelled_status_reaches_the_list_query(): void {
		set_transient( Schema::READY_TRANSIENT, '1' );

		try {
			$db = new LotteryWindowRecordingDb();
			$this->service( $db )->list( array( 'status' => 'cancelled' ) );

			$statements = implode( "\n", array_column( $db->prepared, 'sql' ) );
			$args       = array_merge( ...array_column( $db->prepared, 'args' ) );

			$this->assertStringContainsString( 'award_status=%s', $statements );
			$this->assertContains( 'cancelled', $args );
		} finally {
			delete_transient( Schema::READY_TRANSIENT );
		}
	}

	/**
	 * The ledger payload ships the shared dialog copy with its own title.
	 *
	 * @return void
	 */
	public function test_ledger_strings_include_the_shared_window_copy(): void {
		$strings = Ledger_Strings::records();
		$shared  = Datetime_Strings::window();

		foreach ( array_keys( $shared ) as $key ) {
			$this->assertArrayHasKey( $key, $strings );
		}

		$this->assertSame( '自定义', $strings['labelCustom'] );
		$this->assertSame( '自定义时间范围', $strings['windowTitle'] );
		$this->assertSame( '时间范围', $strings['windowKicker'] );
	}
}
