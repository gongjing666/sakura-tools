<?php
/**
 * Query-budget tests: a request must not repeat a read it already made.
 *
 * These lock in the /lucky fixes — one card inventory count per page view, one
 * current snapshot per request, one shared-pool query for every pool game — so a
 * later refactor cannot quietly reintroduce the duplicate queries Query Monitor
 * reported.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Pools;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Prizes;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Requests;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Snapshots;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Theme_Assets;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Wp_Theme_Assets;

if ( ! class_exists( 'wpdb', false ) ) {
	/**
	 * Minimal $wpdb double for the theme asset adapter.
	 *
	 * Only the members Wp_Theme_Assets touches; rows are canned by the test.
	 */
	#[AllowDynamicProperties]
	final class wpdb { // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Classes.ValidClassName.NotCamelCaps -- Mirrors the WordPress class name the adapter type-hints.

		/**
		 * Table prefix.
		 *
		 * @var string
		 */
		public $prefix = 'wp_';

		/**
		 * Statements seen so far.
		 *
		 * @var array<int,string>
		 */
		public array $queries = array();

		/**
		 * Round trips to the database.
		 *
		 * @var array<int,string>
		 */
		public array $exec = array();

		/**
		 * Rows returned by get_results().
		 *
		 * @var array<int,object>
		 */
		public array $rows = array();

		/**
		 * Interpolate and record.
		 *
		 * @param string $query SQL.
		 * @param mixed  ...$args Values.
		 * @return string
		 */
		public function prepare( string $query, ...$args ): string {
			$this->queries[] = $query;

			return $query;
		}

		/**
		 * Canned rows.
		 *
		 * @param string $query SQL.
		 * @return array<int,object>
		 */
		public function get_results( string $query ): array {
			$this->queries[] = $query;
			$this->exec[]    = $query;

			return $this->rows;
		}
	}
}

/**
 * Counting database double.
 */
final class QueryBudgetFakeDb implements Db {

	/**
	 * Prepared statements.
	 *
	 * @var array<int,string>
	 */
	public array $queries = array();

	/**
	 * Executed statements (one per round trip to the database).
	 *
	 * @var array<int,string>
	 */
	public array $exec = array();

	/**
	 * Queued get_results() responses.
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
	 * Record and return.
	 *
	 * @param string $query SQL.
	 * @param mixed  ...$args Args.
	 * @return string
	 */
	public function prepare( string $query, ...$args ): string {
		$this->queries[] = $query;

		return $query;
	}

	/**
	 * No canned rows.
	 *
	 * @param string $query SQL.
	 * @return object|null
	 */
	public function get_row( string $query ): ?object {
		$this->exec[] = $query;

		return null;
	}

	/**
	 * Canned scalar.
	 *
	 * @param string $query SQL.
	 * @return mixed
	 */
	public function get_var( string $query ) {
		$this->exec[] = $query;

		return $this->var;
	}

	/**
	 * Next queued result set.
	 *
	 * @param string $query SQL.
	 * @return array<int,object>
	 */
	public function get_results( string $query ): array {
		$this->exec[] = $query;

		return $this->resultSets ? (array) array_shift( $this->resultSets ) : array();
	}

	/**
	 * Canned write result.
	 *
	 * @param string $query SQL.
	 * @return int|false
	 */
	public function query( string $query ) {
		$this->exec[] = $query;

		return 1;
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
		$this->exec[] = 'INSERT ' . $table;

		return 1;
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
		$this->exec[] = 'UPDATE ' . $table;

		return 1;
	}
}

/**
 * Pinned clock.
 */
final class QueryBudgetFakeClock implements Clock {

	/**
	 * Now.
	 *
	 * @return string
	 */
	public function now(): string {
		return '2026-12-07 09:00:00';
	}

	/**
	 * Today.
	 *
	 * @return string
	 */
	public function today(): string {
		return '2026-12-07';
	}
}

/**
 * Theme asset double with per-call counters.
 */
final class QueryBudgetFakeAssets implements Theme_Assets {

	/**
	 * card_counts() calls.
	 *
	 * @var array<int,array{type:string,sources:array<int,string>}>
	 */
	public array $counts_calls = array();

	/**
	 * Counts keyed by `type|key`.
	 *
	 * @var array<string,int>
	 */
	public array $counts = array();

	/**
	 * Points.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public function points( int $user_id ): int {
		return 0;
	}

	/**
	 * Balance.
	 *
	 * @param int $user_id User ID.
	 * @return float
	 */
	public function balance( int $user_id ): float {
		return 0.0;
	}

	/**
	 * Apply an asset change.
	 *
	 * @param int    $user_id User ID.
	 * @param string $type Type.
	 * @param float  $value Value.
	 * @param string $order_num Order number.
	 * @param string $label Label.
	 * @param string $desc Description.
	 * @return bool
	 */
	public function update( int $user_id, string $type, float $value, string $order_num, string $label, string $desc ): bool {
		return true;
	}

	/**
	 * Card table.
	 *
	 * @return string
	 */
	public function card_table(): string {
		return 'wp_zibpay_card_password';
	}

	/**
	 * Unclaimed counts.
	 *
	 * @param string            $type Card type.
	 * @param array<int,string> $sources Keys.
	 * @return array<string,int>
	 */
	public function card_counts( string $type, array $sources ): array {
		$this->counts_calls[] = array( 'type' => $type, 'sources' => $sources );

		$out = array();
		foreach ( $sources as $key ) {
			if ( isset( $this->counts[ $type . '|' . $key ] ) ) {
				$out[ $key ] = $this->counts[ $type . '|' . $key ];
			}
		}

		return $out;
	}

	/**
	 * Batches are irrelevant here.
	 *
	 * @return array<int,array{type:string,key:string,available:int,total:int}>
	 */
	public function card_batches(): array {
		return array();
	}

	/**
	 * Drop writer caches.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function invalidate( int $user_id ): void {
	}
}

/**
 * Query budget regressions.
 */
final class LotteryQueryBudgetTest extends TestCase {

	/**
	 * Schema bound to the test prefix.
	 *
	 * @var Schema
	 */
	private Schema $schema;

	/**
	 * Reset the option shim.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$GLOBALS['sakura_test_options'] = array();
		$this->schema                   = new Schema( 'wp_' );
	}

	/**
	 * The same card group is counted once per request.
	 *
	 * @return void
	 */
	public function test_card_counts_is_memoised_per_request(): void {
		$wpdb            = new wpdb();
		$wpdb->rows      = array( (object) array( 'source_key' => 'choujiang-jifen', 'total' => '4' ) );
		$assets          = new Wp_Theme_Assets( $wpdb );

		$first  = $assets->card_counts( 'points_exchange', array( 'choujiang-jifen' ) );
		$second = $assets->card_counts( 'points_exchange', array( 'choujiang-jifen' ) );

		$this->assertSame( array( 'choujiang-jifen' => 4 ), $first );
		$this->assertSame( $first, $second );
		$this->assertCount( 1, $wpdb->exec, 'the same card group must be read once per request' );

		// A different group still reaches the database.
		$assets->card_counts( 'points_exchange', array( 'other-group' ) );
		$this->assertCount( 2, $wpdb->exec );

		// A claim inside the same request drops the memo.
		$assets->flush_card_counts();
		$assets->card_counts( 'points_exchange', array( 'choujiang-jifen' ) );
		$this->assertCount( 3, $wpdb->exec );
	}

	/**
	 * Batch stats map available/total and are memoised like the counts.
	 *
	 * @return void
	 */
	public function test_card_batches_keep_available_and_total_and_are_memoised(): void {
		$wpdb           = new wpdb();
		$wpdb->rows     = array(
			(object) array( 'type' => 'coupon', 'batch' => 'lucky-9', 'total' => '10', 'available' => '7' ),
			(object) array( 'type' => 'vip_exchange', 'batch' => 'choujiang-vip', 'total' => '4', 'available' => '0' ),
		);
		$assets         = new Wp_Theme_Assets( $wpdb );

		$first  = $assets->card_batches();
		$second = $assets->card_batches();

		$this->assertSame(
			array(
				array( 'type' => 'coupon', 'key' => 'lucky-9', 'available' => 7, 'total' => 10 ),
				array( 'type' => 'vip_exchange', 'key' => 'choujiang-vip', 'available' => 0, 'total' => 4 ),
			),
			$first
		);
		$this->assertSame( $first, $second );
		$this->assertCount( 1, $wpdb->exec, 'one batch query per request' );
		$this->assertStringContainsString( 'SUBSTRING_INDEX', $wpdb->queries[0], 'spent batches are folded back onto their source key' );

		$assets->flush_card_counts();
		$assets->card_batches();
		$this->assertCount( 2, $wpdb->exec );
	}

	/**
	 * Keys are order-insensitive for the memo.
	 *
	 * @return void
	 */
	public function test_card_counts_memo_ignores_key_order(): void {
		$wpdb       = new wpdb();
		$assets     = new Wp_Theme_Assets( $wpdb );

		$assets->card_counts( 'points_exchange', array( 'b', 'a' ) );
		$assets->card_counts( 'points_exchange', array( 'a', 'b' ) );

		$this->assertCount( 1, $wpdb->exec );
	}

	/**
	 * The current snapshot is read once unless a publish drops it.
	 *
	 * @return void
	 */
	public function test_current_snapshot_is_memoised(): void {
		$db     = new QueryBudgetFakeDb();
		$repo   = new Snapshots( $db, $this->schema );

		$repo->current();
		$repo->current();
		$this->assertCount( 1, $db->exec );

		$repo->forget();
		$repo->current();
		$this->assertCount( 2, $db->exec );

		// Publishing resets the memo through insert()/activate().
		$repo->insert( array( 'campaign_id' => 1 ) );
		$repo->current();
		$this->assertCount( 4, $db->exec, 'insert and a re-read after the memo was dropped' );
	}

	/**
	 * Every pool game is served by one shared-pool query.
	 *
	 * @return void
	 */
	public function test_active_many_reads_the_shared_pool_once(): void {
		$db    = new QueryBudgetFakeDb();
		$cards = new QueryBudgetFakeAssets();
		$cards->counts['points_exchange|grp'] = 5;
		$prizes = new Prizes( $db, $this->schema, new QueryBudgetFakeClock(), $cards );

		$db->resultSets = array(
			array(
				$this->prize_row( 1, 'common', 'both' ),
				$this->prize_row( 2, 'wheel-only', 'wheel' ),
				$this->prize_row( 3, 'scratch-only', 'scratch' ),
				$this->prize_row( 4, 'card', 'both', 'zib_card_pass', array( 'card_type' => 'points_exchange', 'inventory_key' => 'grp' ) ),
			),
		);

		$sets = $prizes->active_many( array( 'wheel', 'scratch' ) );

		$this->assertCount( 1, $db->exec, 'both games share one query' );
		$this->assertSame( array( 1, 2, 4 ), array_map( static fn( $row ) => (int) $row->id, $sets['wheel'] ) );
		$this->assertSame( array( 1, 3, 4 ), array_map( static fn( $row ) => (int) $row->id, $sets['scratch'] ) );
		$this->assertSame( 5, (int) $sets['wheel'][2]->effective_stock_remaining, 'card stock is capped by the theme group' );
		$this->assertCount( 1, $cards->counts_calls, 'the card group is counted once for both games' );
	}

	/**
	 * Installs without shared items fall back to the legacy per-game pool.
	 *
	 * @return void
	 */
	public function test_active_many_falls_back_to_the_legacy_pool(): void {
		$db     = new QueryBudgetFakeDb();
		$prizes = new Prizes( $db, $this->schema, new QueryBudgetFakeClock() );

		$db->resultSets = array(
			array(),
			array( $this->prize_row( 9, 'legacy-wheel', 'both' ) ),
			array( $this->prize_row( 10, 'legacy-scratch', 'both' ) ),
		);

		$sets = $prizes->active_many( array( 'wheel', 'scratch' ) );

		$this->assertCount( 3, $db->exec, 'one shared probe plus one legacy read per game' );
		$this->assertSame( array( 9 ), array_map( static fn( $row ) => (int) $row->id, $sets['wheel'] ) );
		$this->assertSame( array( 10 ), array_map( static fn( $row ) => (int) $row->id, $sets['scratch'] ) );
	}

	/**
	 * A short first page answers the total without a COUNT.
	 *
	 * @return void
	 */
	public function test_recent_for_user_skips_count_on_a_short_first_page(): void {
		$db      = new QueryBudgetFakeDb();
		$repo    = new Requests( $db, $this->schema, new QueryBudgetFakeClock() );

		$db->resultSets = array( array( (object) array( 'id' => 1 ), (object) array( 'id' => 2 ) ) );
		$result = $repo->recent_for_user( 1, 1, 4 );

		$this->assertSame( 2, $result['total'] );
		$this->assertCount( 1, $db->exec, 'no COUNT query for a partial page' );
	}

	/**
	 * A full page still counts, because more rows may exist.
	 *
	 * @return void
	 */
	public function test_recent_for_user_counts_when_the_page_is_full(): void {
		$db   = new QueryBudgetFakeDb();
		$repo = new Requests( $db, $this->schema, new QueryBudgetFakeClock() );

		$rows = array();
		for ( $i = 1; $i <= 4; $i++ ) {
			$rows[] = (object) array( 'id' => $i );
		}
		$db->resultSets = array( $rows );
		$db->var        = 12;

		$result = $repo->recent_for_user( 1, 1, 4 );

		$this->assertSame( 12, $result['total'] );
		$this->assertCount( 2, $db->exec, 'list query plus one COUNT' );
	}

	/**
	 * A healthy install answers the table guard from options, not SHOW TABLES.
	 *
	 * @return void
	 */
	public function test_table_guard_uses_the_schema_option(): void {
		$GLOBALS['sakura_test_options'][ Schema::VERSION_OPTION ] = Schema::VERSION;

		$db   = new QueryBudgetFakeDb();
		$pool = new Pools( $db, $this->schema );

		$pool->campaign();

		$this->assertCount( 1, $db->exec, 'only the campaign SELECT runs' );
		$this->assertStringNotContainsString( 'SHOW TABLES', $db->exec[0] );
	}

	/**
	 * An install that never finished keeps verifying with SHOW TABLES.
	 *
	 * @return void
	 */
	public function test_table_guard_still_verifies_incomplete_installs(): void {
		$db   = new QueryBudgetFakeDb();
		$pool = new Pools( $db, $this->schema );

		$pool->campaign();

		$this->assertCount( 1, $db->exec, 'the table probe answers false, so the SELECT never runs' );
		$this->assertStringContainsString( 'SHOW TABLES', $db->exec[0] );
	}

	/**
	 * One pool row.
	 *
	 * @param int                 $id             Row id.
	 * @param string              $name           Prize name.
	 * @param string              $audience       Audience.
	 * @param string              $prize_type     Prize type.
	 * @param array<string,mixed> $card           Card payload.
	 * @param int                 $stock          Bucket stock.
	 * @return object
	 */
	private function prize_row( int $id, string $name, string $audience, string $prize_type = 'points', array $card = array(), int $stock = 10 ): object {
		$fulfill = $card ? array( 'payload' => $card ) : array();

		return (object) array(
			'id'                 => $id,
			'pool_item_id'       => $id * 10,
			'name'               => $name,
			'prize_type'         => $prize_type,
			'prize_value'        => 10,
			'fulfillment_json'   => $fulfill ? (string) json_encode( $fulfill ) : '',
			'display_json'       => '',
			'inventory_bucket_id' => $id,
			'weight'             => 1,
			'sort_order'         => $id,
			'audience'           => $audience,
			'stock_total'        => $stock,
			'stock_remaining'    => $stock,
		);
	}
}
