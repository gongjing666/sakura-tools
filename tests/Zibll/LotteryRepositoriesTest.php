<?php
/**
 * Tests for the lottery repositories and their SQL gateways.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Budgets;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Audit;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Board;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Daily;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Events;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Grants;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Prizes;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Requests;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Snapshots;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Budget_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Draw_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Grant_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Rng_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Transaction;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * Records queries and returns canned results.
 */
final class LotteryFakeDb implements Db {

	/**
	 * Prepared queries and their arguments.
	 *
	 * @var array<int,array{sql:string,args:array<int,mixed>}>
	 */
	public array $queries = array();

	/**
	 * Rows returned by get_row()/get_results().
	 *
	 * @var array<int,object>
	 */
	public array $rows = array();

	/**
	 * Optional queued get_results() responses; consumed before $rows.
	 *
	 * @var array<int,array<int,object>>
	 */
	public array $resultSets = array();

	/**
	 * Scalar returned by get_var().
	 *
	 * @var mixed
	 */
	public $var = 0;

	/**
	 * Result of query()/update().
	 *
	 * @var int|false
	 */
	public $writeResult = 1;

	/**
	 * Per-call query() results, consumed before $writeResult.
	 *
	 * @var array<int,int|false>
	 */
	public array $writeResults = array();

	/**
	 * Result of insert().
	 *
	 * @var int|false
	 */
	public $insertResult = 7;

	/**
	 * Insert calls recorded for assertions.
	 *
	 * @var array<int,array{table:string,data:array<string,mixed>}>
	 */
	public array $inserts = array();

	/**
	 * Number of upcoming get_row() calls that must return null (idempotency miss).
	 *
	 * @var int
	 */
	public int $nullRows = 0;

	/**
	 * Prepare and record.
	 *
	 * @param string $query SQL.
	 * @param mixed  ...$args Args.
	 * @return string
	 */
	public function prepare( string $query, ...$args ): string {
		$this->queries[] = array( 'sql' => $query, 'args' => $args );

		return $query;
	}

	/**
	 * One canned row.
	 *
	 * @param string $query SQL.
	 * @return object|null
	 */
	public function get_row( string $query ): ?object {
		if ( false !== strpos( $query, 'budget_counters' ) && false !== strpos( $query, 'reserved,spent' ) ) {
			return (object) array(
				'reserved' => '0.00',
				'spent'    => '0.00',
			);
		}
		if ( $this->nullRows > 0 ) {
			--$this->nullRows;
			return null;
		}

		$row = array_shift( $this->rows );

		return $row instanceof \stdClass ? $row : null;
	}

	/**
	 * Canned scalar.
	 *
	 * @param string $query SQL.
	 * @return mixed
	 */
	public function get_var( string $query ) {
		if ( false !== strpos( $query, 'GET_LOCK' ) || false !== strpos( $query, 'RELEASE_LOCK' ) ) {
			return 1;
		}
		if ( false !== strpos( $query, 'budget_counters' ) && false !== strpos( $query, 'COUNT(*)' ) ) {
			return 8;
		}
		if ( false !== strpos( $query, 'budget_counters' ) && ( false !== strpos( $query, 'shard=0' ) || false !== strpos( $query, 'shard>0' ) ) ) {
			return null;
		}
		if ( false !== strpos( $query, 'budget_counters' ) && false !== strpos( $query, 'SELECT 1 FROM' ) ) {
			return 0;
		}

		return $this->var;
	}

	/**
	 * Canned rows.
	 *
	 * @param string $query SQL.
	 * @return array<int,object>
	 */
	public function get_results( string $query ): array {
		if ( $this->resultSets ) {
			return (array) array_shift( $this->resultSets );
		}

		return $this->rows;
	}

	/**
	 * Canned write result.
	 *
	 * @param string $query SQL.
	 * @return int|false
	 */
	public function query( string $query ) {
		if ( $this->writeResults ) {
			return array_shift( $this->writeResults );
		}

		return $this->writeResult;
	}

	/**
	 * Canned insert id.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $data Data.
	 * @param array<int,string>   $format Formats.
	 * @return int|false
	 */
	public function insert( string $table, array $data, array $format = array() ) {
		$this->inserts[] = array( 'table' => $table, 'data' => $data );

		return $this->insertResult;
	}

	/**
	 * Canned update result.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $data Data.
	 * @param array<string,mixed> $where Where.
	 * @param array<int,string>   $format Formats.
	 * @param array<int,string>   $where_format Where formats.
	 * @return int|false
	 */
	public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() ) {
		return $this->writeResult;
	}
}

/**
 * Pinned clock.
 */
final class LotteryFakeClock implements Clock {

	/**
	 * Current datetime.
	 *
	 * @return string
	 */
	public function now(): string {
		return '2026-12-01 10:00:00';
	}

	/**
	 * Current date.
	 *
	 * @return string
	 */
	public function today(): string {
		return '2026-12-01';
	}
}

/**
 * Repository contract tests.
 */
final class LotteryRepositoriesTest extends TestCase {

	/**
	 * Fake database.
	 *
	 * @var LotteryFakeDb
	 */
	private LotteryFakeDb $db;

	/**
	 * Schema gateway.
	 *
	 * @var Schema
	 */
	private Schema $schema;

	/**
	 * Pinned clock.
	 *
	 * @var LotteryFakeClock
	 */
	private LotteryFakeClock $clock;

	/**
	 * Build fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->db     = new LotteryFakeDb();
		$this->schema = new Schema( 'wp_' );
		$this->clock  = new LotteryFakeClock();
	}

	/**
	 * Current snapshot joins campaigns and snapshots by campaign key.
	 *
	 * @return void
	 */
	public function test_snapshots_current_uses_join(): void {
		$row = (object) array( 'id' => 3 );
		$this->db->rows = array( $row );

		$repo = new Snapshots( $this->db, $this->schema );
		$this->assertSame( $row, $repo->current( 'main' ) );

		$query = $this->db->queries[0];
		$this->assertStringContainsString( 'wp_sakura_lottery_campaigns', $query['sql'] );
		$this->assertStringContainsString( 'wp_sakura_lottery_probability_snapshots', $query['sql'] );
		$this->assertSame( array( 'main' ), $query['args'] );
	}

	/**
	 * by_id targets the snapshots table.
	 *
	 * @return void
	 */
	public function test_snapshots_by_id(): void {
		$this->db->rows = array( (object) array( 'id' => 9 ) );

		$row = ( new Snapshots( $this->db, $this->schema ) )->by_id( 9 );

		$this->assertSame( 9, $row->id );
		$this->assertSame( array( 9 ), $this->db->queries[0]['args'] );
	}

	/**
	 * A zero amount reserves nothing and hits no SQL.
	 *
	 * @return void
	 */
	public function test_budgets_zero_amount_is_noop(): void {
		$repo = new Budgets( $this->db, $this->schema, $this->clock );

		$this->assertSame( array(), $repo->reserve( 1, 'points', 0, 100 ) );
		$this->assertSame( array(), $this->db->queries );
	}

	/**
	 * A zero limit blocks (it does not mean unlimited).
	 *
	 * @return void
	 */
	public function test_budgets_zero_limit_blocks(): void {
		$repo = new Budgets( $this->db, $this->schema, $this->clock );

		$this->assertFalse( $repo->reserve( 1, 'points', 5, 0 ) );
	}

	/**
	 * Reserve initializes the counter then conditionally updates it.
	 *
	 * @return void
	 */
	public function test_budgets_reserve_flow(): void {
		$this->db->writeResult = 1;

		$repo  = new Budgets( $this->db, $this->schema, $this->clock );
		$parts = $repo->reserve( 1, 'points', 10.4, 50 );

		$this->assertIsArray( $parts );
		$this->assertSame( 10.0, array_sum( array_column( $parts, 'amount' ) ) );
		$this->assertGreaterThanOrEqual( 12, count( $this->db->queries ) );
		$this->assertStringContainsString( 'SELECT 1 FROM', $this->db->queries[0]['sql'] );
		$this->assertStringContainsString( 'GET_LOCK', $this->db->queries[2]['sql'] );
		$this->assertStringContainsString( 'INSERT IGNORE', $this->db->queries[3]['sql'] );
		$this->assertStringContainsString( 'SELECT reserved,spent', $this->db->queries[4]['sql'] );
		$this->assertContains( '2026-12-01', $this->db->queries[5]['args'] );
		$this->assertStringContainsString( 'RELEASE_LOCK', $this->db->queries[6]['sql'] );
	}

	/**
	 * An explicit period key is carried through reserve and spend.
	 *
	 * @return void
	 */
	public function test_budgets_use_explicit_period(): void {
		$this->db->writeResult = 1;
		$repo                  = new Budgets( $this->db, $this->schema, $this->clock );

		$parts = $repo->reserve( 1, 'points', 10, 50, '2026-12-31' );
		$this->assertIsArray( $parts );
		$this->assertTrue( $repo->spend( 1, 'points', 10, '2026-12-31', $parts ) );

		$spend_queries = array_values(
			array_filter(
				$this->db->queries,
				static function ( array $query ): bool {
					return false !== strpos( $query['sql'], 'reserved=reserved-CAST' );
				}
			)
		);
		$this->assertCount( 2, $spend_queries );
		foreach ( $spend_queries as $query ) {
			$this->assertContains( '2026-12-31', $query['args'] );
		}
	}

	/**
	 * A reserve that loses the conditional update returns false.
	 *
	 * @return void
	 */
	public function test_budgets_reserve_denied(): void {
		$this->db->writeResult = 0;

		$this->assertFalse( ( new Budgets( $this->db, $this->schema, $this->clock ) )->reserve( 1, 'balance', 5, 50 ) );
	}

	/**
	 * Spend converts reservation into spent liability.
	 *
	 * @return void
	 */
	public function test_budgets_spend(): void {
		$this->db->writeResult = 1;

		$this->assertTrue( ( new Budgets( $this->db, $this->schema, $this->clock ) )->spend( 1, 'balance', 2 ) );
		$this->assertStringContainsString( 'spent=spent+', $this->db->queries[0]['sql'] );
	}

	/**
	 * Due grants filter pending/retry_wait rows by next_attempt_at.
	 *
	 * @return void
	 */
	public function test_grants_due(): void {
		$row            = (object) array( 'id' => 1 );
		$this->db->rows = array( $row );

		$rows = ( new Grants( $this->db, $this->schema, $this->clock ) )->due( 5 );

		$this->assertSame( array( $row ), $rows );
		$this->assertStringContainsString( "grant_status IN ('pending','retry_wait')", $this->db->queries[0]['sql'] );
		$this->assertContains( 5, $this->db->queries[0]['args'] );
	}

	/**
	 * claim only succeeds when the CAS update touched one row.
	 *
	 * @return void
	 */
	public function test_grants_claim(): void {
		$this->db->writeResult = 1;
		$this->assertTrue( ( new Grants( $this->db, $this->schema, $this->clock ) )->claim( 9 ) );

		$this->db->writeResult = 0;
		$this->assertFalse( ( new Grants( $this->db, $this->schema, $this->clock ) )->claim( 9 ) );
	}

	/**
	 * counts maps grouped rows.
	 *
	 * @return void
	 */
	public function test_grants_counts(): void {
		$this->db->rows = array(
			(object) array( 'grant_status' => 'pending', 'total' => '2' ),
			(object) array( 'grant_status' => 'delivered', 'total' => '5' ),
		);

		$this->assertSame( array( 'pending' => 2, 'delivered' => 5 ), ( new Grants( $this->db, $this->schema, $this->clock ) )->counts() );
	}

	/**
	 * Requests lookups use the requests table and prepared args.
	 *
	 * @return void
	 */
	public function test_requests_lookup(): void {
		$this->db->rows = array( (object) array( 'id' => 12 ) );

		$repo = new Requests( $this->db, $this->schema );
		$this->assertSame( 12, $repo->find_by_uuid( 'uuid-1' )->id );
		$this->assertStringContainsString( 'wp_sakura_lottery_requests', $this->db->queries[0]['sql'] );
		$this->assertSame( array( 'uuid-1' ), $this->db->queries[0]['args'] );
	}

	/**
	 * Win counting filters prize types and award statuses.
	 *
	 * @return void
	 */
	public function test_requests_count_wins(): void {
		$this->db->var = 2;

		$repo = new Requests( $this->db, $this->schema );
		$this->assertSame( 2, $repo->count_wins_between( 7, '2026-12-01 00:00:00', '2026-12-02 00:00:00' ) );
		$this->assertStringContainsString( "prize_type<>'none'", $this->db->queries[0]['sql'] );
		$this->assertStringContainsString( "'shipped'", $this->db->queries[0]['sql'] );
		$this->assertSame( array( 7, '2026-12-01 00:00:00', '2026-12-02 00:00:00' ), $this->db->queries[0]['args'] );
	}

	/**
	 * Active prizes read the shared pool narrowed by audience.
	 *
	 * @return void
	 */
	public function test_prizes_active_joins_pool_tables(): void {
		$this->db->rows = array( (object) array( 'prize_catalog_id' => 1, 'stock_remaining' => '3' ) );

		$rows = ( new Prizes( $this->db, $this->schema, $this->clock ) )->active( 'wheel' );

		$this->assertSame( 3, $rows[0]->effective_stock_remaining );
		$query = $this->db->queries[0];
		foreach ( array( 'campaigns', 'pools', 'pool_items', 'prize_catalog', 'inventory_buckets' ) as $table ) {
			$this->assertStringContainsString( 'wp_sakura_lottery_' . $table, $query['sql'] );
		}
		$this->assertSame( array( 'main', 'shared', 'wheel' ), $query['args'] );
		$this->assertStringContainsString( "i.audience IN ('both',%s)", $query['sql'] );
	}

	/**
	 * Installs without shared items still read the legacy per-game pool.
	 *
	 * @return void
	 */
	public function test_prizes_active_falls_back_to_the_legacy_pool(): void {
		$this->db->resultSets = array(
			array(),
			array( (object) array( 'prize_catalog_id' => 2, 'stock_remaining' => '1' ) ),
		);

		$rows = ( new Prizes( $this->db, $this->schema, $this->clock ) )->active( 'scratch' );

		$this->assertCount( 2, $this->db->queries );
		$this->assertSame( array( 'main', 'shared', 'scratch' ), $this->db->queries[0]['args'] );
		$this->assertSame( array( 'main', 'scratch' ), $this->db->queries[1]['args'] );
		$this->assertSame( 1, $rows[0]->effective_stock_remaining );
	}

	/**
	 * Bucket lookups skip empty id lists and bind ids as integers.
	 *
	 * @return void
	 */
	public function test_prizes_buckets(): void {
		$repo = new Prizes( $this->db, $this->schema, $this->clock );
		$this->assertSame( array(), $repo->buckets( array( 0, 0 ) ) );

		$this->db->rows = array( (object) array( 'id' => 1 ) );
		$repo->buckets( array( 1, 2 ) );

		$this->assertStringContainsString( 'IN (%d,%d)', $this->db->queries[0]['sql'] );
		$this->assertSame( array( 1, 2 ), $this->db->queries[0]['args'] );
	}

	/**
	 * Claiming a card is one conditional update.
	 *
	 * @return void
	 */
	public function test_prizes_claim_card(): void {
		$this->db->writeResult = 1;

		$ok = ( new Prizes( $this->db, $this->schema, $this->clock ) )->claim_card( 'wp_zibpay_card_password', 'vip', 'batch-1', 'marker', '2026-12-01 10:00:00' );

		$this->assertSame( 1, $ok );
		$this->assertStringContainsString( "status='0'", $this->db->queries[0]['sql'] );
		$this->assertStringNotContainsString( 'CAST(other', $this->db->queries[0]['sql'], 'the batch equality must be indexable' );
		$this->assertContains( 'marker', $this->db->queries[0]['args'] );
	}

	/**
	 * A stale request must see the live item/catalog status.
	 *
	 * @return void
	 */
	public function test_prizes_is_active_item(): void {
		$this->db->var = 1;
		$repo         = new Prizes( $this->db, $this->schema, $this->clock );

		$this->assertTrue( $repo->is_active_item( 11, 3 ) );
		$this->assertStringContainsString( 'i.status=1', $this->db->queries[0]['sql'] );
		$this->assertStringContainsString( 'c.status=1', $this->db->queries[0]['sql'] );
		$this->assertSame( array( 11, 3 ), $this->db->queries[0]['args'] );

		$this->db->var = 0;
		$this->assertFalse( $repo->is_active_item( 11, 3 ) );
	}

	/**
	 * Recovery only fails a request that is still admitted and processing.
	 *
	 * @return void
	 */
	public function test_requests_fail_admitted_is_guarded(): void {
		$repo = new Requests( $this->db, $this->schema );
		$this->db->writeResult = 1;

		$this->assertTrue( $repo->fail_admitted( 9, 'boom', '2026-12-01 10:00:00' ) );
		$sql = $this->db->queries[0]['sql'];
		$this->assertStringContainsString( "request_status='admitted'", $sql );
		$this->assertStringContainsString( "award_status='processing'", $sql );
		$this->assertStringContainsString( 'WHERE id=%d', $sql );

		$this->db->writeResult = 0;
		$this->assertFalse( $repo->fail_admitted( 9, 'boom', '2026-12-01 10:00:00' ) );
	}

	/**
	 * Grant worker updates only a request that is still waiting for the user.
	 *
	 * @return void
	 */
	public function test_requests_advance_from_grant_is_guarded(): void {
		$repo = new Requests( $this->db, $this->schema );
		$this->db->writeResult = 1;

		$this->assertTrue(
			$repo->advance_from_grant( 9, 'pending_claim', 'pending_claim', 'claim_pending', '2026-12-01 10:00:00' )
		);
		$query = $this->db->queries[0];
		$this->assertStringContainsString( "request_status='settled'", $query['sql'] );
		$this->assertStringContainsString( 'award_status=%s', $query['sql'] );
		$this->assertSame( 9, $query['args'][3] );
		$this->assertSame( 'pending_claim', $query['args'][4] );

		$this->db->writeResult = 0;
		$this->assertFalse(
			$repo->advance_from_grant( 9, 'pending_claim', 'pending_claim', 'claim_pending', '2026-12-01 10:00:00' )
		);
	}

	/**
	 * Current board read uses the boards table.
	 *
	 * @return void
	 */
	public function test_board_current(): void {
		$board          = (object) array( 'id' => 2 );
		$this->db->rows = array( $board );
		$repo           = new Board( $this->db, $this->schema, $this->clock );
		$this->assertSame( $board, $repo->current( 5 ) );
		$this->assertStringContainsString( 'wp_sakura_lottery_boards', $this->db->queries[0]['sql'] );
	}

	/**
	 * Tiles are read in index order.
	 *
	 * @return void
	 */
	public function test_board_tiles_order(): void {
		$this->db->rows = array( (object) array( 'tile_index' => 0 ) );

		( new Board( $this->db, $this->schema, $this->clock ) )->tiles( 2 );

		$this->assertStringContainsString( 'ORDER BY tile_index ASC', $this->db->queries[0]['sql'] );
	}

	/**
	 * Dice state decodes to board/position/laps and saves as JSON.
	 *
	 * @return void
	 */
	public function test_board_state_and_save(): void {
		$this->db->var = (string) json_encode( array( 'board_id' => 2, 'position' => 7, 'laps' => 1 ) );
		$repo         = new Board( $this->db, $this->schema, $this->clock );
		$this->assertSame( array( 'board_id' => 2, 'position' => 7, 'laps' => 1 ), $repo->state( 1 ) );

		$this->db->writeResult = 1;
		$this->assertTrue( $repo->save_state( 1, 9, 2, 2 ) );
		$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $this->db->queries[1]['sql'] );
	}

	/**
	 * Audit insert writes one row.
	 *
	 * @return void
	 */
	public function test_audit_insert(): void {
		$repo = new Audit( $this->db, $this->schema );
		$this->assertSame( 7, $repo->insert( array( 'event_type' => 'draw' ) ) );
	}

	/**
	 * Audit_Service sanitizes type, status and message.
	 *
	 * @return void
	 */
	public function test_audit_service_sanitizes(): void {
		$service = new Audit_Service( new Audit( $this->db, $this->schema ), $this->clock );
		$this->assertTrue( $service->record( 'Draw!', 'SUCCESS', '<b>hi</b> hello', array( 'a' => 1 ), 'uuid-1', 7 ) );

		$row = $this->db->inserts[0]['data'];
		$this->assertSame( 'draw', $row['event_type'] );
		$this->assertSame( 'success', $row['event_status'] );
		$this->assertSame( 'hi hello', $row['message'] );
		$this->assertSame( '2026-12-01 10:00:00', $row['created_at'] );
	}

	/**
	 * Budget_Service reads the limit from settings; 0 still blocks.
	 *
	 * @return void
	 */
	public function test_budget_service_uses_settings_limit(): void {
		$service = new Budget_Service( new Budgets( $this->db, $this->schema, $this->clock ), new Settings() );
		$this->assertSame( 0.0, $service->limit( 'points' ) );
		$this->assertFalse( $service->reserve( 1, 'points', 5 ) );

		$GLOBALS['sakura_test_options'][ Settings::OPTION ] = array( 'lottery_budget_daily_points' => 50 );
		$service = new Budget_Service( new Budgets( $this->db, $this->schema, $this->clock ), new Settings() );
		$this->assertSame( 50.0, $service->limit( 'points' ) );
		$this->db->writeResult = 1;
		$this->assertIsArray( $service->reserve( 1, 'points', 5 ) );
	}

	/**
	 * Grant_Service builds the legacy award operation and status.
	 *
	 * @return void
	 */
	public function test_grant_service_enqueue(): void {
		$this->db->writeResult = 1;
		$prize = (object) array( 'prize_type' => 'physical', 'prize_catalog_id' => 3, 'name' => 'tee', 'prize_value' => 0, 'payload' => '{}' );

		$out = ( new Grant_Service( new Grants( $this->db, $this->schema, $this->clock ) ) )->enqueue( 1, 7, $prize, 'uuid-1' );

		$this->assertSame( 'pending_claim', $out['status'] );
		$this->assertContains( 'award_physical', $this->db->queries[0]['args'] );
	}

	/**
	 * The grant worker never writes an already-advanced request back to waiting.
	 *
	 * @return void
	 */
	public function test_grant_worker_uses_the_advanced_request_guard(): void {
		$grant = (object) array(
			'id'           => 1,
			'request_id'   => 9,
			'operation'    => 'award_physical',
			'attempt_count' => 0,
		);
		$this->db->resultSets = array( array( $grant ), array() );
		// recover lease, claim grant, mark delivered, guarded request update (0 rows).
		$this->db->writeResults = array( 1, 1, 1, 0 );

		$service = new Grant_Service(
			new Grants( $this->db, $this->schema, $this->clock ),
			new Requests( $this->db, $this->schema )
		);
		$out = $service->process( 1 );

		$this->assertSame( 1, $out['processed'] );
		$this->assertSame( 1, $out['awaiting_claim'] );

		$statements = implode( "\n", array_column( $this->db->queries, 'sql' ) );
		$this->assertStringContainsString( "request_status='settled'", $statements );
		$this->assertStringContainsString( 'award_status=%s', $statements );
	}

	/**
	 * Draw_Service rejects bad input before any transaction.
	 *
	 * @return void
	 */
	public function test_draw_rejects_invalid_input(): void {
		$tx = new LotteryFakeTransaction();
		$service = $this->make_draw( $tx );

		$this->assertSame( 'game_disabled', $service->draw( 7, 'nope', '11111111-1111-4111-8111-111111111111' )->get_error_code() );
		$this->assertSame( 'invalid_request_id', $service->draw( 7, 'wheel', 'bad' )->get_error_code() );
		$this->assertSame( 0, $tx->begins );
	}

	/**
	 * The REST controller and service share the same v4 UUID rule.
	 *
	 * @return void
	 */
	public function test_draw_uuid_validation_is_shared(): void {
		$this->assertTrue( Draw_Service::is_valid_uuid( '11111111-1111-4111-8111-111111111111' ) );
		$this->assertFalse( Draw_Service::is_valid_uuid( '11111111-1111-1111-8111-111111111111' ) );
		$this->assertFalse( Draw_Service::is_valid_uuid( 'not-a-uuid' ) );
	}

	/**
	 * A closed activity returns before opening a transaction.
	 *
	 * @return void
	 */
	public function test_draw_activity_disabled(): void {
		$tx = new LotteryFakeTransaction();
		$service = $this->make_draw( $tx );

		$result = $service->draw( 7, 'wheel', '11111111-1111-4111-8111-111111111111' );

		$this->assertSame( 'activity_disabled', $result->get_error_code() );
		$this->assertSame( 0, $tx->begins );
	}

	/**
	 * Happy path: begin → lock → insert admitted → commit.
	 *
	 * @return void
	 */
	public function test_draw_registers_admitted_request(): void {
		$tx = new LotteryFakeTransaction();
		$service = $this->make_draw( $tx );
		$GLOBALS['sakura_test_options'][ Settings::OPTION ] = array( 'lottery_enabled' => 1 );

		$this->db->rows = array(
			null,
			(object) array( 'id' => 3, 'campaign_id' => 1, 'snapshot_hash' => str_repeat( 'a', 64 ), 'algorithm_version' => 'crypto_v1' ),
			null,
			(object) array( 'id' => 9, 'user_id' => 7, 'game' => 'wheel', 'request_status' => 'admitted', 'award_status' => 'processing' ),
		);
		$this->db->var = 99;
		$this->db->insertResult = 9;

		$result = $service->draw( 7, 'wheel', '11111111-1111-4111-8111-111111111111' );

		$this->assertSame( 'pending', $result['settlement'] );
		$this->assertSame( 1, $tx->begins );
		$this->assertSame( 1, $tx->commits );
		$this->assertSame( '11111111-1111-4111-8111-111111111111', $this->db->inserts[0]['data']['request_uuid'] );
	}

	/**
	 * Dice admission freezes the board content into result_json.
	 *
	 * @return void
	 */
	public function test_draw_freezes_dice_board(): void {
		$tx      = new LotteryFakeTransaction();
		$service = $this->make_draw( $tx );
		$GLOBALS['sakura_test_options'][ Settings::OPTION ] = array(
			'lottery_enabled'      => 1,
			'lottery_dice_enabled' => 1,
		);

		$this->db->rows = array(
			null,
			(object) array( 'id' => 3, 'campaign_id' => 1, 'snapshot_hash' => str_repeat( 'a', 64 ), 'algorithm_version' => 'crypto_v1' ),
			null,
			(object) array( 'id' => 4, 'campaign_id' => 1, 'tile_count' => 2, 'snapshot_hash' => 'board-hash', 'rules_json' => '{"max_laps":3}' ),
			(object) array( 'id' => 9, 'user_id' => 7, 'game' => 'dice', 'request_status' => 'admitted', 'award_status' => 'processing' ),
		);
		$this->db->resultSets = array(
			array(
				(object) array( 'tile_index' => 0, 'name' => '起点', 'effect_type' => 'none', 'effect_params' => '{}' ),
				(object) array( 'tile_index' => 1, 'name' => '奖励', 'effect_type' => 'points', 'effect_params' => '{"value":10}' ),
			),
		);
		$this->db->var         = 99;
		$this->db->insertResult = 9;

		$result = $service->draw( 7, 'dice', '11111111-1111-4111-8111-111111111111' );

		$this->assertSame( 'pending', $result['settlement'] );
		$stored = json_decode( (string) $this->db->inserts[0]['data']['result_json'], true );
		$this->assertSame( 4, $stored['board_snapshot']['id'] );
		$this->assertSame( 'board-hash', $stored['board_snapshot']['snapshot_hash'] );
		$this->assertCount( 2, $stored['board_snapshot']['tiles'] );
	}

	/**
	 * A failed insert rolls the transaction back.
	 *
	 * @return void
	 */
	public function test_draw_insert_failure_rolls_back(): void {
		$tx = new LotteryFakeTransaction();
		$service = $this->make_draw( $tx );
		$GLOBALS['sakura_test_options'][ Settings::OPTION ] = array( 'lottery_enabled' => 1 );
		$this->db->rows = array(
			null,
			(object) array( 'id' => 3, 'campaign_id' => 1, 'snapshot_hash' => str_repeat( 'a', 64 ), 'algorithm_version' => 'crypto_v1' ),
			null,
		);
		$this->db->var = 99;
		$this->db->insertResult = false;

		$result = $service->draw( 7, 'wheel', '11111111-1111-4111-8111-111111111111' );

		$this->assertSame( 'draw_failed', $result->get_error_code() );
		$this->assertSame( 1, $tx->rollbacks );
	}

	/**
	 * A settled UUID replays without opening a transaction.
	 *
	 * @return void
	 */
	public function test_draw_replays_settled_request(): void {
		$tx = new LotteryFakeTransaction();
		$service = $this->make_draw( $tx );
		$this->db->rows = array( (object) array( 'id' => 9, 'user_id' => 7, 'game' => 'wheel', 'request_status' => 'settled', 'award_status' => 'awarded' ) );

		$result = $service->draw( 7, 'wheel', '11111111-1111-4111-8111-111111111111' );

		$this->assertTrue( $result['replayed'] );
		$this->assertSame( 0, $tx->begins );
	}

	/**
	 * Daily counters initialize then lock the row, and increment one column.
	 *
	 * @return void
	 */
	public function test_daily_lock_and_increment(): void {
		$this->db->writeResult = 1;
		$this->db->rows = array( (object) array( 'id' => 5, 'free_used' => '0' ) );
		$repo = new Daily( $this->db, $this->schema, $this->clock );

		$row = $repo->lock( 7, '2026-12-01', 'wheel' );
		$this->assertSame( 5, $row->id );
		$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $this->db->queries[0]['sql'] );
		$this->assertStringContainsString( 'FOR UPDATE', $this->db->queries[1]['sql'] );
		$this->assertTrue( $repo->increment( 5, true ) );
		$this->assertStringContainsString( 'free_used=free_used+1', $this->db->queries[2]['sql'] );
	}

	/**
	 * Events append with max(seq)+1 and read back in order.
	 *
	 * @return void
	 */
	public function test_events_append_and_read(): void {
		$this->db->var = 2;
		$this->db->insertResult = 1;
		$repo = new Events( $this->db, $this->schema, $this->clock );

		$this->assertTrue( $repo->add( 9, 'settled', 'success', array( 'a' => 1 ) ) );
		$this->assertSame( 3, $this->db->inserts[0]['data']['event_seq'] );
		$this->assertSame( 'settled', $this->db->inserts[0]['data']['event_type'] );
		$this->assertStringContainsString( 'GET_LOCK', $this->db->queries[0]['sql'] );

		$repo->for_request( 9 );
		$found = '';
		foreach ( $this->db->queries as $query ) {
			if ( false !== strpos( $query['sql'], 'ORDER BY event_seq ASC' ) ) {
				$found = $query['sql'];
			}
		}
		$this->assertStringContainsString( 'ORDER BY event_seq ASC', $found );
	}

	/**
	 * Bucket stock is locked then consumed with a positive-stock guard.
	 *
	 * @return void
	 */
	public function test_prizes_bucket_stock(): void {
		$this->db->rows = array( (object) array( 'stock_remaining' => '2' ) );
		$this->db->writeResult = 1;
		$repo = new Prizes( $this->db, $this->schema, $this->clock );

		$this->assertSame( 2, (int) $repo->lock_bucket( 1, 3 )->stock_remaining );
		$this->assertTrue( $repo->consume_bucket( 1, 3 ) );
		$this->assertStringContainsString( 'stock_remaining>0', $this->db->queries[1]['sql'] );
	}

	/**
	 * Won counts group by pool item; locking read uses FOR UPDATE.
	 *
	 * @return void
	 */
	public function test_requests_won_counts_and_lock(): void {
		$this->db->rows = array( (object) array( 'pool_item_id' => 3, 'won_count' => '2' ) );
		$repo = new Requests( $this->db, $this->schema );

		$this->assertSame( array( 3 => 2 ), $repo->won_counts( 7, array( 3 ) ) );
		$this->assertStringContainsString( 'GROUP BY pool_item_id', $this->db->queries[0]['sql'] );
		$this->assertSame( array( 7, 3 ), $this->db->queries[0]['args'] );

		$repo->find_by_id_for_update( 12 );
		$this->assertStringContainsString( 'FOR UPDATE', $this->db->queries[1]['sql'] );
	}

	/**
	 * The user-center counters and types come from one aggregate query.
	 *
	 * @return void
	 */
	public function test_requests_user_record_summary(): void {
		$this->db->rows = array(
			(object) array( 'prize_type' => 'points', 'award_status' => 'awarded', 'c' => '5' ),
			(object) array( 'prize_type' => 'physical', 'award_status' => 'pending_claim', 'c' => '1' ),
			(object) array( 'prize_type' => 'physical', 'award_status' => 'shipped', 'c' => '1' ),
			(object) array( 'prize_type' => 'virtual', 'award_status' => 'manual_pending', 'c' => '1' ),
			(object) array( 'prize_type' => 'none', 'award_status' => 'awarded', 'c' => '6' ),
		);
		$repo = new Requests( $this->db, $this->schema );

		$this->assertSame(
			array(
				'draws'   => 14,
				'wins'    => 8,
				'pending' => 2,
				'types'   => array(
					'points'        => 5,
					'balance'       => 0,
					'zib_card_pass' => 0,
					'coupon'        => 0,
					'physical'      => 2,
					'virtual'       => 1,
				),
			),
			$repo->user_record_summary( 7 )
		);
		$this->assertStringContainsString( 'GROUP BY prize_type,award_status', $this->db->queries[0]['sql'] );
		$this->assertStringContainsString( "award_status NOT IN ('processing','failed')", $this->db->queries[0]['sql'] );
		$this->assertSame( array( 7 ), $this->db->queries[0]['args'] );
	}

	/**
	 * The wins view uses the same definition as the counter and pages the rows.
	 *
	 * @return void
	 */
	public function test_requests_user_records_only_wins(): void {
		$this->db->rows = array( (object) array( 'id' => 1 ) );
		$repo           = new Requests( $this->db, $this->schema );

		$this->assertCount( 1, $repo->user_records( 7, true, 2, 10 ) );
		$this->assertStringContainsString( "prize_type<>'none'", $this->db->queries[0]['sql'] );
		$this->assertStringContainsString( 'prize_payload', $this->db->queries[0]['sql'] );
		$this->assertStringContainsString( 'LIMIT %d OFFSET %d', $this->db->queries[0]['sql'] );
		$this->assertSame( array( 7, 10, 10 ), $this->db->queries[0]['args'] );

		$repo->user_records( 7, false, 1, 10 );
		$this->assertStringNotContainsString( "prize_type<>'none'", $this->db->queries[1]['sql'] );
	}

	/**
	 * High-value and single-type filters add their own predicate and argument.
	 *
	 * @return void
	 */
	public function test_requests_user_records_filters(): void {
		$this->db->rows = array( (object) array( 'id' => 1 ) );
		$repo           = new Requests( $this->db, $this->schema );

		$repo->user_records( 7, true, 1, 10, 'high' );
		$this->assertStringContainsString( "prize_type IN ('zib_card_pass','coupon','physical','virtual')", $this->db->queries[0]['sql'] );
		$this->assertSame( array( 7, 10, 0 ), $this->db->queries[0]['args'] );

		$repo->user_records( 7, true, 1, 10, 'physical' );
		$this->assertStringContainsString( 'prize_type=%s', $this->db->queries[1]['sql'] );
		$this->assertSame( array( 7, 'physical', 10, 0 ), $this->db->queries[1]['args'] );

		$this->db->var = '17';
		$this->assertSame( 17, $repo->count_user_records( 7, true, 'high' ) );
		$this->assertStringContainsString( 'COUNT(*)', $this->db->queries[2]['sql'] );
		$this->assertSame( array( 7 ), $this->db->queries[2]['args'] );

		$repo->count_user_records( 7, true, 'coupon' );
		$this->assertSame( array( 7, 'coupon' ), $this->db->queries[3]['args'] );
	}

	/**
	 * Builds a Draw_Service with a fake transaction.
	 *
	 * @param LotteryFakeTransaction $tx Transaction fake.
	 * @return Draw_Service
	 */
	private function make_draw( LotteryFakeTransaction $tx ): Draw_Service {
		return new Draw_Service(
			$tx,
			new Requests( $this->db, $this->schema ),
			new Snapshots( $this->db, $this->schema ),
			new Settings(),
			$this->clock,
			new Rng_Service( 'test-salt' ),
			new Audit_Service( new Audit( $this->db, $this->schema ), $this->clock ),
			new Board( $this->db, $this->schema, $this->clock )
		);
	}
}

/**
 * Transaction fake with call counters.
 */
final class LotteryFakeTransaction implements Transaction {

	/**
	 * Call counters.
	 *
	 * @var array<string,int>
	 */
	public int $begins = 0;

	/**
	 * Commits.
	 *
	 * @var int
	 */
	public int $commits = 0;

	/**
	 * Rollbacks.
	 *
	 * @var int
	 */
	public int $rollbacks = 0;

	/**
	 * Begin.
	 *
	 * @return bool
	 */
	public function begin(): bool {
		++$this->begins;
		return true;
	}

	/**
	 * Commit.
	 *
	 * @return bool
	 */
	public function commit(): bool {
		++$this->commits;
		return true;
	}

	/**
	 * Rollback.
	 *
	 * @return bool
	 */
	public function rollback(): bool {
		++$this->rollbacks;
		return true;
	}
}
