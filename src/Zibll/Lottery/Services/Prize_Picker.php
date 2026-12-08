<?php
/**
 * Weighted prize selection bound to the committed RNG.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use WP_Error;

/**
 * Pure port of Engine::pick_prize/weighted_pick.
 *
 * Items are already enriched with effective stock and pool metadata; the
 * caller owns the database work.
 */
final class Prize_Picker {

	/**
	 * Randomness service.
	 *
	 * @var Rng_Service
	 */
	private Rng_Service $rng;

	/**
	 * Whether the campaign allows winning the same pool item repeatedly.
	 *
	 * @var bool
	 */
	private bool $allow_repeat;

	/**
	 * Store the RNG only.
	 *
	 * @param Rng_Service $rng          Randomness.
	 * @param bool        $allow_repeat Global repeat switch.
	 */
	public function __construct( Rng_Service $rng, bool $allow_repeat = true ) {
		$this->rng          = $rng;
		$this->allow_repeat = $allow_repeat;
	}

	/**
	 * Select one eligible item.
	 *
	 * @param array<int,array<string,mixed>> $items       Enriched pool items.
	 * @param array<int,int>                 $won         Won counts by pool_item_id.
	 * @param string                         $seed        Committed seed.
	 * @param string                         $context     RNG context.
	 * @return object|null|WP_Error
	 */
	public function pick( array $items, array $won, string $seed, string $context ) {
		if ( ! $items ) {
			return new WP_Error( 'pool_configuration_invalid', __( '当前玩法的奖池配置无效，请联系管理员。', 'sakura-imgopt' ) );
		}

		$eligible           = array();
		$total              = 0;
		$configured_count   = 0;
		$stock_count        = 0;
		$user_limited_count = 0;

		foreach ( $items as $item ) {
			if ( empty( $item['status'] ) || empty( $item['catalog_status'] ) || empty( $item['weight'] ) ) {
				continue;
			}
			++$configured_count;

			$catalog_id = (int) ( $item['prize_catalog_id'] ?? 0 );
			$bucket_id  = (int) ( $item['inventory_bucket_id'] ?? 0 );
			$plugin     = (int) ( $item['plugin_stock_remaining'] ?? 0 );
			$effective  = (int) ( $item['effective_stock_remaining'] ?? $plugin );
			if ( $catalog_id < 1 || $bucket_id < 1 || 0 === $plugin || 0 === $effective ) {
				continue;
			}
			++$stock_count;

			$limit = (int) ( $item['per_user_limit'] ?? 0 );
			if ( ! $this->allow_repeat && 'none' !== (string) ( $item['prize_type'] ?? 'none' ) ) {
				$limit = 1;
			}
			if ( $limit > 0 && 'none' !== (string) ( $item['prize_type'] ?? 'none' ) ) {
				$hits = (int) ( $won[ (int) ( $item['pool_item_id'] ?? 0 ) ] ?? 0 );
				if ( $hits >= $limit ) {
					++$user_limited_count;
					continue;
				}
			}

			$total     += max( 1, (int) $item['weight'] );
			$eligible[] = $item;
		}

		if ( ! $eligible || $total < 1 ) {
			if ( $configured_count > 0 && 0 === $stock_count ) {
				return new WP_Error( 'pool_stock_exhausted', __( '当前玩法的奖品库存已发完，请稍后再来。', 'sakura-imgopt' ) );
			}
			if ( $stock_count > 0 && $user_limited_count >= $stock_count ) {
				return new WP_Error( 'pool_user_limit_reached', __( '你已达到当前奖池奖品的领取上限。', 'sakura-imgopt' ) );
			}

			return new WP_Error( 'pool_configuration_invalid', __( '当前玩法的奖池配置无效，请联系管理员。', 'sakura-imgopt' ) );
		}

		return $this->weighted_pick( $eligible, $seed, $context );
	}

	/**
	 * Weighted pick with proof data attached.
	 *
	 * @param array<int,array<string,mixed>> $items   Eligible items.
	 * @param string                         $seed    Seed.
	 * @param string                         $context Context.
	 * @return object|null
	 */
	private function weighted_pick( array $items, string $seed, string $context ): ?object {
		$total = 0;
		foreach ( $items as $item ) {
			$total += max( 1, (int) ( $item['weight'] ?? 1 ) );
		}
		if ( $total < 1 ) {
			return null;
		}

		$pairs = array();
		foreach ( $items as $item ) {
			$pairs[] = array( (int) ( $item['pool_item_id'] ?? 0 ), max( 1, (int) ( $item['weight'] ?? 1 ) ) );
		}

		$roll = '' !== $seed ? $this->rng->roll( $seed, $context . '|pool', 1, $total ) : random_int( 1, $total );

		$eligible_hash = hash( 'sha256', (string) ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $pairs ) : json_encode( $pairs ) ) );
		$ceiling       = 0;
		foreach ( $items as $item ) {
			$weight   = max( 1, (int) ( $item['weight'] ?? 1 ) );
			$ceiling += $weight;
			if ( $roll <= $ceiling ) {
				$selected                       = (object) $item;
				$selected->_zse_rng_roll        = $roll;
				$selected->_zse_rng_total       = $total;
				$selected->_zse_rng_range_start = $ceiling - $weight + 1;
				$selected->_zse_rng_range_end   = $ceiling;
				$selected->_zse_eligible_hash   = $eligible_hash;
				$selected->_zse_eligible_items  = $pairs;

				return $selected;
			}
		}

		return null;
	}
}
