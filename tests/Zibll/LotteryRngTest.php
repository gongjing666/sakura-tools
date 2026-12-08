<?php
/**
 * Tests for the committed lottery randomness service.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Rng_Service;

/**
 * Covers byte-for-byte compatibility with ZSE_Lottery_Engine 2.66.1.
 */
final class LotteryRngTest extends TestCase {

	/**
	 * Fixed salt used by every vector.
	 */
	private const SALT = 'fixed-salt-for-baseline';

	/**
	 * Vector recorded from the legacy implementation.
	 */
	private const SEED = 'ad5341f4e021dee290d945d60e984501dbe94890f33c403e94a66ad910e59ec9';

	/**
	 * Legacy commitment for the same context.
	 */
	private const COMMITMENT = '95c876f8bec10dd0e275a95f6c1631bf8d3b3378ee54bcd0fd9dea6a97a99cd8';

	/**
	 * The same salt, context and range must produce the legacy numbers.
	 *
	 * @return void
	 */
	public function test_matches_legacy_vector(): void {
		$rng = new Rng_Service( self::SALT );

		$this->assertSame( self::SEED, $rng->seed( 'test-context' ) );
		$this->assertSame( self::COMMITMENT, $rng->commitment( self::SEED, 'test-context' ) );
		$this->assertSame( 223, $rng->roll( self::SEED, 'test-context', 1, 1000 ) );
	}

	/**
	 * A proof built by the service verifies and carries the documented shape.
	 *
	 * @return void
	 */
	public function test_proof_verifies(): void {
		$rng   = new Rng_Service( self::SALT );
		$proof = $rng->proof( 'ctx-1', 1, 1000 );

		$this->assertSame( Rng_Service::VERSION, $proof['version'] );
		$this->assertSame( Rng_Service::ALGORITHM, $proof['random_method'] );
		$this->assertSame( 'pool', $proof['purpose'] );
		$this->assertTrue( $rng->verify( $proof ) );
	}

	/**
	 * A changed commitment is rejected.
	 *
	 * @return void
	 */
	public function test_tampered_commitment_is_rejected(): void {
		$rng              = new Rng_Service( self::SALT );
		$proof            = $rng->proof( 'ctx-2', 1, 1000 );
		$proof['commitment'] = str_repeat( 'a', 64 );
		$result           = $rng->verify( $proof );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rng_commitment_mismatch', $result->get_error_code() );
	}

	/**
	 * A changed roll is rejected after replay.
	 *
	 * @return void
	 */
	public function test_tampered_roll_is_rejected(): void {
		$rng           = new Rng_Service( self::SALT );
		$proof         = $rng->proof( 'ctx-3', 1, 1000 );
		$proof['roll'] = (int) $proof['roll'] + 1;
		$result        = $rng->verify( $proof );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rng_roll_mismatch', $result->get_error_code() );
	}

	/**
	 * Missing fields are reported, not fataled.
	 *
	 * @return void
	 */
	public function test_incomplete_proof_is_rejected(): void {
		$result = ( new Rng_Service( self::SALT ) )->verify( array( 'version' => Rng_Service::VERSION ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rng_proof_incomplete', $result->get_error_code() );
	}

	/**
	 * Dice proofs must cover 1..6 and nothing else.
	 *
	 * @return void
	 */
	public function test_dice_range_is_enforced(): void {
		$rng = new Rng_Service( self::SALT );

		$this->assertTrue( $rng->verify( $rng->proof( 'ctx-dice', 1, 6, 'dice' ) ) );

		$result = $rng->verify( $rng->proof( 'ctx-dice', 1, 5, 'dice' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rng_dice_range_invalid', $result->get_error_code() );
	}

	/**
	 * A different salt must produce a different seed.
	 *
	 * @return void
	 */
	public function test_seed_depends_on_salt(): void {
		$a = ( new Rng_Service( 'salt-a' ) )->seed( 'ctx' );
		$b = ( new Rng_Service( 'salt-b' ) )->seed( 'ctx' );

		$this->assertNotSame( $a, $b );
	}
}
