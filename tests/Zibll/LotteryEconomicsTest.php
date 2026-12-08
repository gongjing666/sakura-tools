<?php
/**
 * Tests for the pure Economics_Service.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Economics_Service;

/**
 * Pins expected value, board conversion and the pass/fail report.
 */
final class LotteryEconomicsTest extends TestCase {

	/**
	 * Weighted expectation and fungible value.
	 *
	 * @return void
	 */
	public function test_expected_value(): void {
		$items = array(
			array( 'type' => 'points', 'value' => 100, 'weight' => 1 ),
			array( 'type' => 'balance', 'value' => 1, 'weight' => 3 ),
		);

		$out = ( new Economics_Service( 0.01 ) )->expected( $items, 0.1 );

		$this->assertSame( 25.0, $out['points'] );
		$this->assertSame( 0.75, $out['balance'] );
		$this->assertSame( 1.0, $out['fungible'] );
		$this->assertSame( 10.0, $out['rate'] );
		$this->assertSame( 4, $out['weight'] );
	}

	/**
	 * assumed_value feeds the non-fungible bucket.
	 *
	 * @return void
	 */
	public function test_assumed_value(): void {
		$out = ( new Economics_Service( 0.01 ) )->expected(
			array( array( 'type' => 'virtual', 'value' => 0, 'weight' => 2, 'assumed_value' => 3 ) ),
			0.1
		);

		$this->assertSame( 3.0, $out['assets'] );
		$this->assertSame( 3.0, $out['total'] );
	}

	/**
	 * Board simulation converts points and balance into yuan.
	 *
	 * @return void
	 */
	public function test_board_expected(): void {
		$out = ( new Economics_Service( 0.01 ) )->board_expected(
			array( 'rolls' => 10, 'points' => 100.0, 'balance' => 0.5, 'tiles' => array( 1 => 10 ) ),
			0.5
		);

		$this->assertSame( 1.5, $out['fungible'] );
		$this->assertSame( 3.0, $out['rate'] );
		$this->assertSame( 'saved_board', $out['source'] );
	}

	/**
	 * Healthy numbers pass with no issues.
	 *
	 * @return void
	 */
	public function test_report_passes_when_below_cost(): void {
		$games = array( 'wheel' => array( 'rate' => 0.5, 'fungible' => 0.02, 'cost' => 0.1 ) );
		$board = array( 'rate' => 0.4 );
		$out   = ( new Economics_Service() )->report( $games, $board, 0.1, 1000 );

		$this->assertTrue( $out['pass'] );
		$this->assertSame( array(), $out['issues'] );
	}

	/**
	 * At or above 100% returns, every leak is reported.
	 *
	 * @return void
	 */
	public function test_report_flags_leaks(): void {
		$games = array(
			'wheel'   => array( 'rate' => 1.0, 'fungible' => 0.05, 'cost' => 0.1 ),
			'scratch' => array( 'rate' => 0.2, 'fungible' => 0.2, 'cost' => 0.1 ),
		);
		$board = array( 'rate' => 1.2 );
		$out   = ( new Economics_Service() )->report( $games, $board, 0.1, 1000 );

		$this->assertFalse( $out['pass'] );
		$this->assertCount( 3, $out['issues'] );
	}
}
