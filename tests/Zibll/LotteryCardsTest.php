<?php
/**
 * Tests for the shared card vocabulary.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Cards;

/**
 * Card types, binding keys and effective stock.
 */
final class LotteryCardsTest extends TestCase {

	/**
	 * A new card row stores -1 and defers to the live theme count.
	 *
	 * @return void
	 */
	public function test_effective_stock_defers_to_the_theme_count(): void {
		self::assertSame( 7, Cards::effective( -1, 7 ) );
		self::assertSame( 0, Cards::effective( -1, 0 ) );
	}

	/**
	 * A legacy bucket still caps the theme count.
	 *
	 * @return void
	 */
	public function test_effective_stock_keeps_a_legacy_cap(): void {
		self::assertSame( 3, Cards::effective( 3, 7 ) );
		self::assertSame( 7, Cards::effective( 9, 7 ) );
		self::assertSame( 0, Cards::effective( 0, 7 ) );
		self::assertSame( 0, Cards::effective( -1, -4 ) );
	}

	/**
	 * Only the six zibpay types may be bound; both prize types count as cards.
	 *
	 * @return void
	 */
	public function test_card_types_and_prize_types(): void {
		self::assertTrue( Cards::is_prize( 'zib_card_pass' ) );
		self::assertTrue( Cards::is_prize( 'coupon' ) );
		self::assertFalse( Cards::is_prize( 'points' ) );

		foreach ( Cards::TYPES as $type ) {
			self::assertTrue( Cards::accepts( $type ), $type );
		}
		self::assertFalse( Cards::accepts( 'invit_code' ) );
	}

	/**
	 * Delivery markers rewrite `other`; they are never a source batch.
	 *
	 * @return void
	 */
	public function test_delivery_markers_are_not_source_batches(): void {
		self::assertTrue( Cards::is_valid_key( 'lucky-9' ) );
		self::assertFalse( Cards::is_valid_key( '' ) );
		self::assertFalse( Cards::is_valid_key( 'lucky-9_shipped_zse_lottery_abc' ) );
		self::assertFalse( Cards::is_valid_key( 'lucky-9_SHIPPED_1' ) );
	}

	/**
	 * The binding is read from the fulfillment payload only.
	 *
	 * @return void
	 */
	public function test_binding_reads_type_and_key_from_the_payload(): void {
		$json = (string) wp_json_encode(
			array(
				'payload' => array( 'card_type' => 'Coupon', 'inventory_key' => ' lucky-9 ' ),
				'allow_repeat' => false,
			)
		);

		self::assertSame( array( 'type' => 'coupon', 'key' => 'lucky-9' ), Cards::binding( $json ) );
		self::assertSame( array( 'type' => '', 'key' => '' ), Cards::binding( 'not-json' ) );
		self::assertSame( array( 'type' => '', 'key' => '' ), Cards::binding( '' ) );
	}
}
