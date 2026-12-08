<?php
/**
 * Tests for the pools repository baseline.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Pools;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * Baseline stability and sensitivity.
 */
final class LotteryPoolsTest extends TestCase {

	/**
	 * Build a repository with an inert database double.
	 *
	 * @return Pools
	 */
	private function repo(): Pools {
		$db = new class() implements Db {
			/**
			 * Prepare.
			 *
			 * @param string $query SQL.
			 * @param mixed  ...$args Args.
			 * @return string
			 */
			public function prepare( string $query, ...$args ): string {
				return $query;
			}

			/**
			 * Row.
			 *
			 * @param string $query SQL.
			 * @return object|null
			 */
			public function get_row( string $query ): ?object {
				return null;
			}

			/**
			 * Scalar.
			 *
			 * @param string $query SQL.
			 * @return mixed
			 */
			public function get_var( string $query ) {
				return 0;
			}

			/**
			 * Rows.
			 *
			 * @param string $query SQL.
			 * @return array<int,object>
			 */
			public function get_results( string $query ): array {
				return array();
			}

			/**
			 * Write.
			 *
			 * @param string $query SQL.
			 * @return int|false
			 */
			public function query( string $query ) {
				return 1;
			}

			/**
			 * Insert.
			 *
			 * @param string              $table Table.
			 * @param array<string,mixed> $data Data.
			 * @param array<int,string>   $format Formats.
			 * @return int|false
			 */
			public function insert( string $table, array $data, array $format = array() ) {
				return 1;
			}

			/**
			 * Update.
			 *
			 * @param string              $table Table.
			 * @param array<string,mixed> $data Data.
			 * @param array<string,mixed> $where Where.
			 * @param array<int,string>   $format Formats.
			 * @param array<int,string>   $where_format Where formats.
			 * @return int|false
			 */
			public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() ) {
				return 1;
			}
		};

		return new Pools( $db, new Schema( 'wp_' ) );
	}

	/**
	 * Same rows produce the same digest; stock/weight changes it.
	 *
	 * @return void
	 */
	public function test_baseline_is_stable_and_sensitive(): void {
		$rows = array(
			(object) array( 'pool_item_id' => 1, 'prize_catalog_id' => 1, 'inventory_bucket_id' => 1, 'name' => 'A', 'prize_type' => 'points', 'prize_value' => 10, 'weight' => 1, 'per_user_limit' => 0, 'sort_order' => 0, 'item_status' => 1, 'catalog_status' => 1, 'stock_total' => 5, 'stock_remaining' => 5 ),
		);
		$repo = $this->repo();

		$first  = $repo->baseline( $rows );
		$second = $repo->baseline( $rows );
		$this->assertSame( $first, $second );
		$this->assertSame( 64, strlen( $first ) );

		$rows[0]->weight = 2;
		$this->assertNotSame( $first, $repo->baseline( $rows ) );
	}

	/**
	 * A game reads the shared pool narrowed to its own audience.
	 *
	 * @return void
	 */
	public function test_a_game_reads_the_shared_pool_by_audience(): void {
		$db = new class() implements Db {
			/**
			 * Prepared argument lists, in call order.
			 *
			 * @var array<int,array<int,mixed>>
			 */
			public array $args = array();

			/**
			 * Record args and hand the template back.
			 *
			 * @param string $query SQL.
			 * @param mixed  ...$args Args.
			 * @return string
			 */
			public function prepare( string $query, ...$args ): string {
				$this->args[] = $args;

				return $query;
			}

			/**
			 * Row.
			 *
			 * @param string $query SQL.
			 * @return object|null
			 */
			public function get_row( string $query ): ?object {
				return null;
			}

			/**
			 * Scalar: the pools table exists.
			 *
			 * @param string $query SQL.
			 * @return mixed
			 */
			public function get_var( string $query ) {
				return 1;
			}

			/**
			 * Rows.
			 *
			 * @param string $query SQL.
			 * @return array<int,object>
			 */
			public function get_results( string $query ): array {
				return array( (object) array( 'pool_item_id' => 7, 'audience' => 'both' ) );
			}

			/**
			 * Write.
			 *
			 * @param string $query SQL.
			 * @return int|false
			 */
			public function query( string $query ) {
				return 1;
			}

			/**
			 * Insert.
			 *
			 * @param string              $table  Table.
			 * @param array<string,mixed> $data   Data.
			 * @param array<int,string>   $format Formats.
			 * @return int|false
			 */
			public function insert( string $table, array $data, array $format = array() ) {
				return 1;
			}

			/**
			 * Update.
			 *
			 * @param string              $table        Table.
			 * @param array<string,mixed> $data         Data.
			 * @param array<string,mixed> $where        Where.
			 * @param array<int,string>   $format       Formats.
			 * @param array<int,string>   $where_format Where formats.
			 * @return int|false
			 */
			public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() ) {
				return 1;
			}
		};

		$rows = ( new Pools( $db, new Schema( 'wp_' ) ) )->items( 3, 'wheel' );

		$this->assertCount( 1, $rows );
		// args[0] is the table-exists probe; args[1] is the item query.
		$this->assertSame( array( 3, 'shared', 'wheel' ), $db->args[1] );
	}

	/**
	 * An empty shared pool keeps the legacy per-game pool working.
	 *
	 * @return void
	 */
	public function test_an_empty_shared_pool_falls_back_to_the_legacy_pool(): void {
		$db = new class() implements Db {
			/**
			 * Prepared argument lists, in call order.
			 *
			 * @var array<int,array<int,mixed>>
			 */
			public array $args = array();

			/**
			 * Prepared argument lists, in call order.
			 *
			 * @var int
			 */
			private int $reads = 0;

			/**
			 * Record args and hand the template back.
			 *
			 * @param string $query SQL.
			 * @param mixed  ...$args Args.
			 * @return string
			 */
			public function prepare( string $query, ...$args ): string {
				$this->args[] = $args;

				return $query;
			}

			/**
			 * Row.
			 *
			 * @param string $query SQL.
			 * @return object|null
			 */
			public function get_row( string $query ): ?object {
				return null;
			}

			/**
			 * Scalar: the pools table exists.
			 *
			 * @param string $query SQL.
			 * @return mixed
			 */
			public function get_var( string $query ) {
				return 1;
			}

			/**
			 * Rows: the shared pool is empty, the legacy pool has one item.
			 *
			 * @param string $query SQL.
			 * @return array<int,object>
			 */
			public function get_results( string $query ): array {
				$this->reads++;

				return 1 === $this->reads ? array() : array( (object) array( 'pool_item_id' => 9 ) );
			}

			/**
			 * Write.
			 *
			 * @param string $query SQL.
			 * @return int|false
			 */
			public function query( string $query ) {
				return 1;
			}

			/**
			 * Insert.
			 *
			 * @param string              $table  Table.
			 * @param array<string,mixed> $data   Data.
			 * @param array<int,string>   $format Formats.
			 * @return int|false
			 */
			public function insert( string $table, array $data, array $format = array() ) {
				return 1;
			}

			/**
			 * Update.
			 *
			 * @param string              $table        Table.
			 * @param array<string,mixed> $data         Data.
			 * @param array<string,mixed> $where        Where.
			 * @param array<int,string>   $format       Formats.
			 * @param array<int,string>   $where_format Where formats.
			 * @return int|false
			 */
			public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() ) {
				return 1;
			}
		};

		$rows = ( new Pools( $db, new Schema( 'wp_' ) ) )->items( 3, 'scratch' );

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 3, 'shared', 'scratch' ), $db->args[1] );
		$this->assertSame( array( 3, 'scratch' ), $db->args[2] );
	}

}
