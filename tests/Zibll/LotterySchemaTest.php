<?php
/**
 * Tests for the lottery schema gateway.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;

/**
 * Covers the 16-table name gateway.
 */
final class LotterySchemaTest extends TestCase {

	/**
	 * Every stable key maps to a prefixed sakura_lottery_ table.
	 *
	 * @return void
	 */
	public function test_maps_all_sixteen_tables(): void {
		$schema = new Schema( 'wp_' );
		$tables = $schema->tables();

		$this->assertCount( 16, $tables );
		$this->assertSame( 'wp_sakura_lottery_requests', $tables['requests'] );
		$this->assertSame( 'wp_sakura_lottery_board_tiles', $tables['board_tiles'] );

		foreach ( Schema::TABLES as $key => $suffix ) {
			$this->assertSame( 'wp_sakura_lottery_' . $suffix, $schema->table( $key ) );
		}
	}

	/**
	 * An unknown key must throw instead of returning a broken table name.
	 *
	 * @return void
	 */
	public function test_unknown_key_throws(): void {
		$this->expectException( InvalidArgumentException::class );

		( new Schema( 'wp_' ) )->table( 'does_not_exist' );
	}

	/**
	 * 2.7.0 adds the sharded budget counter key.
	 *
	 * @return void
	 */
	public function test_version_tracks_the_shared_pool_column(): void {
		$this->assertSame( '2.7.0', ( new Schema( 'wp_' ) )->version() );
	}
}
