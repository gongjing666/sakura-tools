<?php
/**
 * Tests for the pure Board_Simulator.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Board_Simulator;

/**
 * Pins the legacy hash, movement, effects and simulation.
 */
final class LotteryBoardSimulatorTest extends TestCase {

	/**
	 * Canonical two-tile board.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function board(): array {
		return array(
			0 => array( 'name' => '起点', 'effect_type' => 'start', 'effect_params' => array() ),
			1 => array( 'name' => '积分', 'effect_type' => 'reward_points', 'effect_params' => array( 'value' => 5 ) ),
		);
	}

	/**
	 * Hash matches the 2.66.1 implementation byte for byte.
	 *
	 * @return void
	 */
	public function test_hash_matches_legacy_vectors(): void {
		$sim = new Board_Simulator();

		$this->assertSame(
			'e291aa0e003ed413f941e8e9cb4c38430d8c94b5798b5a44935072d4b8bfd728',
			$sim->snapshot_hash( $this->board(), array( 'max_laps' => 0 ) )
		);
		$this->assertSame(
			'762d74705dcaa5682c8c30d9fcff599b9f2e7e289ae8700d9a622ff6d88096ae',
			$sim->snapshot_hash( $this->board(), array() )
		);
	}

	/**
	 * Movement and finish detection.
	 *
	 * @return void
	 */
	public function test_move_and_normalize(): void {
		$sim = new Board_Simulator();

		$this->assertSame( array( 'position' => 3, 'laps' => 0, 'reached_end' => false ), $sim->move( 0, 3, 12 ) );
		$this->assertSame( array( 'position' => 11, 'laps' => 1, 'reached_end' => true ), $sim->move( 10, 3, 12 ) );
		$this->assertSame( 5, $sim->normalize_position( 5, 12 ) );
		$this->assertSame( 0, $sim->normalize_position( 11, 12 ) );
	}

	/**
	 * A move lands on the destination and triggers the destination reward.
	 *
	 * @return void
	 */
	public function test_effects_trigger_the_move_destination(): void {
		$sim   = new Board_Simulator();
		$tiles = array(
			0 => array( 'name' => '起点', 'effect_type' => 'start', 'effect_params' => array() ),
			1 => array( 'name' => '前进', 'effect_type' => 'move', 'effect_params' => array( 'delta' => 1 ) ),
			2 => array( 'name' => '积分', 'effect_type' => 'reward_points', 'effect_params' => array( 'value' => 5 ) ),
		);

		$resolved = $sim->resolve_effects( 1, $tiles, 3 );

		$this->assertSame( 2, $resolved['final_position'] );
		$this->assertCount( 2, $resolved['events'] );
		$this->assertSame( 'move', $resolved['events'][0]['type'] );
		$this->assertSame( 2, $resolved['events'][0]['position'] );
		$this->assertSame( 'reward_points', $resolved['events'][1]['type'] );
		$this->assertSame( 2, $resolved['events'][1]['tile_index'] );
		$this->assertSame( 5.0, (float) $resolved['events'][1]['payload']['value'] );
	}

	/**
	 * A move/teleport loop is stopped by the visited set.
	 *
	 * @return void
	 */
	public function test_effects_stop_on_a_cycle(): void {
		$sim   = new Board_Simulator();
		$tiles = array(
			0 => array( 'name' => 'A', 'effect_type' => 'move', 'effect_params' => array( 'delta' => 1 ) ),
			1 => array( 'name' => 'B', 'effect_type' => 'move', 'effect_params' => array( 'delta' => -1 ) ),
		);

		$resolved = $sim->resolve_effects( 0, $tiles, 2 );

		$this->assertLessThanOrEqual( Board_Simulator::MAX_EVENTS, count( $resolved['events'] ) );
		$this->assertContains( $resolved['final_position'], array( 0, 1 ) );
	}

	/**
	 * Validation rejects unusable tile sets.
	 *
	 * @return void
	 */
	public function test_validate_rejects_invalid_sets(): void {
		$sim = new Board_Simulator();

		$this->assertInstanceOf( WP_Error::class, $sim->validate( array( 0 => array( 'effect_type' => 'start' ) ) ) );

		$bad = $this->board();
		$bad[0]['effect_type'] = 'empty';
		$this->assertInstanceOf( WP_Error::class, $sim->validate( $bad ) );

		$this->assertTrue( $sim->validate( $this->board() ) );
	}

	/**
	 * A deterministic dice source makes the replay reproducible.
	 *
	 * @return void
	 */
	public function test_simulation_is_reproducible(): void {
		$sim  = new Board_Simulator();
		$dice = static fn( int $i ): int => 1;
		$out  = $sim->simulate( $this->board(), 4, $dice );

		$this->assertSame( 4, $out['rolls'] );
		$this->assertSame( 5.0, (float) $out['points'] );
		$this->assertSame( 0.0, $out['balance'] );
		$this->assertSame( 4, $out['tiles'][1] );
	}

	/**
	 * Zero rolls is rejected.
	 *
	 * @return void
	 */
	public function test_simulation_rejects_zero_rolls(): void {
		$this->expectException( InvalidArgumentException::class );

		( new Board_Simulator() )->simulate( $this->board(), 0 );
	}
}
