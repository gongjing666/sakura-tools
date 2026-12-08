<?php
/**
 * Tests for the weighted Prize_Picker.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Prize_Picker;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Rng_Service;

/**
 * Pins eligibility filtering and weighted selection.
 */
final class LotteryPrizePickerTest extends TestCase {

	/**
	 * Two eligible items.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function items(): array {
		return array(
			array(
				'pool_item_id'      => 11,
				'prize_catalog_id'  => 1,
				'inventory_bucket_id' => 1,
				'plugin_stock_remaining' => 5,
				'effective_stock_remaining' => 5,
				'weight'            => 1,
				'status'            => 1,
				'catalog_status'    => 1,
				'prize_type'        => 'points',
				'prize_value'       => 10,
				'per_user_limit'    => 0,
			),
			array(
				'pool_item_id'      => 22,
				'prize_catalog_id'  => 2,
				'inventory_bucket_id' => 2,
				'plugin_stock_remaining' => 5,
				'effective_stock_remaining' => 5,
				'weight'            => 3,
				'status'            => 1,
				'catalog_status'    => 1,
				'prize_type'        => 'balance',
				'prize_value'       => 1,
				'per_user_limit'    => 0,
			),
		);
	}

	/**
	 * The selected item is the one covering the committed roll.
	 *
	 * @return void
	 */
	public function test_weighted_pick_is_deterministic(): void {
		$rng    = new Rng_Service( 'test-salt' );
		$picker = new Prize_Picker( $rng );
		$seed   = $rng->seed( 'ctx' );
		$roll   = $rng->roll( $seed, 'ctx|pool', 1, 4 );

		$picked = $picker->pick( $this->items(), array(), $seed, 'ctx' );

		$this->assertSame( $roll <= 1 ? 11 : 22, $picked->pool_item_id );
		$this->assertSame( 4, $picked->_zse_rng_total );
	}

	/**
	 * A reached per-user limit removes the item.
	 *
	 * @return void
	 */
	public function test_user_limit_excludes_item(): void {
		$items                       = $this->items();
		$items[0]['per_user_limit']  = 1;
		$items[1]['plugin_stock_remaining'] = 0;
		$items[1]['effective_stock_remaining'] = 0;
		$rng    = new Rng_Service( 'test-salt' );
		$picker = new Prize_Picker( $rng );

		$picked = $picker->pick( $items, array( 11 => 1 ), $rng->seed( 'ctx' ), 'ctx' );

		$this->assertInstanceOf( WP_Error::class, $picked );
		$this->assertSame( 'pool_user_limit_reached', $picked->get_error_code() );
	}

	/**
	 * The global repeat switch makes each prize once per user even when the
	 * per-item limit is 0.
	 *
	 * @return void
	 */
	public function test_global_repeat_switch_limits_each_prize_once(): void {
		$rng    = new Rng_Service( 'test-salt' );
		$picker = new Prize_Picker( $rng, false );

		$picked = $picker->pick( $this->items(), array( 11 => 1 ), $rng->seed( 'ctx' ), 'ctx' );

		$this->assertSame( 22, $picked->pool_item_id );
	}

	/**
	 * Zero stock everywhere reports exhaustion.
	 *
	 * @return void
	 */
	public function test_stock_exhausted(): void {
		$items = $this->items();
		foreach ( $items as $i => $item ) {
			$items[ $i ]['plugin_stock_remaining']    = 0;
			$items[ $i ]['effective_stock_remaining'] = 0;
		}
		$picker = new Prize_Picker( new Rng_Service( 'salt' ) );

		$result = $picker->pick( $items, array(), 'seed', 'ctx' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'pool_stock_exhausted', $result->get_error_code() );
	}

	/**
	 * An empty pool is a configuration error.
	 *
	 * @return void
	 */
	public function test_empty_pool(): void {
		$result = ( new Prize_Picker( new Rng_Service( 'salt' ) ) )->pick( array(), array(), 'seed', 'ctx' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'pool_configuration_invalid', $result->get_error_code() );
	}
}
