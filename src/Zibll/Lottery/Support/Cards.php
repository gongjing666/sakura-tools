<?php
/**
 * Theme card/coupon vocabulary shared by the lottery services.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * The six zibpay card types, plus the stock rules that go with them.
 *
 * A card prize owns no numeric stock of its own: the theme's card table is the
 * source of truth, and one pool item binds exactly one `(type, other)` batch.
 * The plugin bucket therefore only acts as a legacy cap for rows saved before
 * that rule; new rows store -1 and defer to the live theme count.
 */
final class Cards {

	/**
	 * Every card type the lottery may bind.
	 */
	public const TYPES = array( 'coupon', 'vip_coupon', 'custom', 'balance_charge', 'points_exchange', 'vip_exchange' );

	/**
	 * Is this a zib_card_pass/coupon prize type?
	 *
	 * @param string $prize_type Prize type.
	 * @return bool
	 */
	public static function is_prize( string $prize_type ): bool {
		return 'zib_card_pass' === $prize_type || 'coupon' === $prize_type;
	}

	/**
	 * Is this a card type the lottery may bind?
	 *
	 * @param string $card_type Theme card type.
	 * @return bool
	 */
	public static function accepts( string $card_type ): bool {
		return in_array( $card_type, self::TYPES, true );
	}

	/**
	 * Delivery markers rewrite `other`; a source batch can never contain one.
	 *
	 * @param string $inventory_key Theme card batch (`other` column).
	 * @return bool
	 */
	public static function is_valid_key( string $inventory_key ): bool {
		return '' !== $inventory_key && false === stripos( $inventory_key, '_shipped_' );
	}

	/**
	 * Read the `(type, key)` binding out of one fulfillment JSON document.
	 *
	 * @param string $fulfillment_json Stored `fulfillment_json` column.
	 * @return array{type:string,key:string}
	 */
	public static function binding( string $fulfillment_json ): array {
		$data    = json_decode( $fulfillment_json, true );
		$payload = is_array( $data ) && isset( $data['payload'] ) && is_array( $data['payload'] ) ? $data['payload'] : array();

		return array(
			'type' => strtolower( trim( (string) ( $payload['card_type'] ?? '' ) ) ),
			'key'  => trim( (string) ( $payload['inventory_key'] ?? '' ) ),
		);
	}

	/**
	 * Effective stock: the theme count, capped by a legacy plugin bucket.
	 *
	 * @param int $plugin_bucket Bucket remaining (-1 = no plugin cap).
	 * @param int $theme_available Unclaimed cards in the bound batch.
	 * @return int
	 */
	public static function effective( int $plugin_bucket, int $theme_available ): int {
		$theme = max( 0, $theme_available );

		if ( $plugin_bucket < 0 ) {
			return $theme;
		}

		return max( 0, min( $plugin_bucket, $theme ) );
	}
}
