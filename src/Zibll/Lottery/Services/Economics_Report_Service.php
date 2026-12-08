<?php
/**
 * Economic self-check read model for the admin pages.
 *
 * Turns the two probability pools and the saved dice board into one report:
 * cost, expected payoff, return rate and fungible expected value per game,
 * plus the pass/fail issues from Economics_Service.
 *
 * Non-fungible prizes (physical, virtual, card passwords) have no known money
 * value here, so they contribute 0 to the expected value. The report says so
 * instead of inventing a price.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use Sakura\ImageOptimizer\Zibll\Lottery\Context;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;

/**
 * Cached economics report built from the composition root.
 */
final class Economics_Report_Service {

	/**
	 * Transient holding the last report.
	 */
	public const TRANSIENT = 'sakura_lottery_economics_report';

	/**
	 * Cache lifetime in seconds.
	 */
	public const TTL = 600;

	/**
	 * Board rolls used for the report; the admin refresh button is explicit.
	 */
	public const ROLLS = 200000;

	/**
	 * Yuan value of one point, matching Economics_Service.
	 */
	private const POINT_VALUE = 0.01;

	/**
	 * Composition root.
	 *
	 * @var Context
	 */
	private Context $ctx;

	/**
	 * Store the context only.
	 *
	 * @param Context $ctx Composition root.
	 */
	public function __construct( Context $ctx ) {
		$this->ctx = $ctx;
	}

	/**
	 * Cached report, recomputed when asked.
	 *
	 * @param bool $refresh Skip the cache.
	 * @return array<string,mixed>
	 */
	public function report( bool $refresh = false ): array {
		if ( ! $refresh && function_exists( 'get_transient' ) ) {
			$cached = get_transient( self::TRANSIENT );
			if ( is_array( $cached ) && isset( $cached['games'] ) ) {
				return $cached;
			}
		}

		$report = $this->compute();
		if ( function_exists( 'set_transient' ) ) {
			set_transient( self::TRANSIENT, $report, self::TTL );
		}

		return $report;
	}

	/**
	 * Build the report from the live pools and board.
	 *
	 * @return array<string,mixed>
	 */
	private function compute(): array {
		$settings  = $this->ctx->settings();
		$cost_type = (string) $settings->string( 'lottery_cost_type' );
		$economics = new Economics_Service( self::POINT_VALUE );
		$games     = array();
		$pools     = array();
		$factory   = $this->ctx->pool_service();

		foreach ( array( 'wheel', 'scratch' ) as $game ) {
			$data     = $factory->data( $game );
			$items    = array();
			$disabled = 0;
			$stock_zero = 0;
			if ( ! is_wp_error( $data ) ) {
				foreach ( (array) ( $data['items'] ?? array() ) as $item ) {
					if ( 1 !== (int) ( $item['status'] ?? 0 ) || 1 !== (int) ( $item['catalog_status'] ?? 0 ) ) {
						++$disabled;
						continue;
					}
					if ( 0 === (int) ( $item['effective_stock_remaining'] ?? 0 ) ) {
						++$stock_zero;
						continue;
					}
					$items[] = array(
						'type'   => (string) ( $item['prize_type'] ?? '' ),
						'value'  => (float) ( $item['prize_value'] ?? 0 ),
						'weight' => (int) ( $item['weight'] ?? 0 ),
					);
				}
			}

			$cost   = $this->cost( $game, $cost_type, $settings );
			$expect = $economics->expected( $items, $cost );
			$pools[ $game ] = array(
				'game'         => $game,
				'label'        => 'wheel' === $game ? __( '轮盘', 'sakura-imgopt' ) : __( '刮刮乐', 'sakura-imgopt' ),
				'enabled'      => $settings->bool( 'lottery_' . $game . '_enabled' ),
				'item_count'   => count( $items ),
				'disabled'     => $disabled,
				'stock_zero'   => $stock_zero,
				'cost'         => (float) $expect['cost'],
				'points'       => (float) $expect['points'],
				'balance'      => (float) $expect['balance'],
				'fungible'     => (float) $expect['fungible'],
				'total'        => (float) $expect['total'],
				'rate'         => (float) $expect['rate'],
				'weight'       => (int) $expect['weight'],
				'available'    => $items && $this->game_enabled( $settings, $game ),
			);
			// Keep the display fields (enabled/available/item counts) on the same row
			// the verdict reads, so the card and the issues cannot disagree.
			$games[ $game ] = array_merge( $expect, $pools[ $game ] );
		}

		$board_sim = $this->ctx->board_service()->simulate( null, self::ROLLS );
		$board     = array(
			'available' => false,
			'reason'    => '',
			'source'    => 'saved_board',
			'rolls'     => self::ROLLS,
			'points'    => 0.0,
			'balance'   => 0.0,
			'fungible'  => 0.0,
			'total'     => 0.0,
			'rate'      => 0.0,
			'cost'      => $this->cost( 'dice', $cost_type, $settings ),
			'tiles'     => array(),
			'enabled'   => $settings->bool( 'lottery_dice_enabled' ),
		);

		if ( is_wp_error( $board_sim ) ) {
			$board['reason'] = $board_sim->get_error_message();
		} else {
			$expected        = $economics->board_expected( $board_sim, (float) $board['cost'], 'saved_board' );
			$board           = array_merge( $board, $expected, array( 'available' => true ) );
			$board['tiles']  = (array) ( $board_sim['tiles'] ?? array() );
			$board['rolls']  = (int) ( $board_sim['rolls'] ?? self::ROLLS );
			$board['distribution'] = (array) ( $board_sim['distribution'] ?? array() );
		}
		$games['dice'] = $board;

		$verdict = $economics->report( $games, $board, (float) $board['cost'], (int) $board['rolls'] );

		return array(
			'generated_at' => function_exists( 'current_time' ) ? (string) current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
			'cost_type'    => $cost_type,
			'point_value'  => self::POINT_VALUE,
			'rolls'        => (int) $board['rolls'],
			'games'        => $games,
			'board'        => $board,
			'issues'       => (array) $verdict['issues'],
			'pass'         => (bool) $verdict['pass'],
			'cached'       => false,
		);
	}

	/**
	 * Money cost of one draw, in yuan.
	 *
	 * @param string   $game      wheel|scratch|dice.
	 * @param string   $cost_type points|balance|none.
	 * @param Settings $settings  Settings.
	 * @return float
	 */
	private function cost( string $game, string $cost_type, Settings $settings ): float {
		if ( 'none' === $cost_type ) {
			return 0.0;
		}

		$amount = max( 0.0, (float) $settings->float( 'lottery_' . $game . '_cost' ) );

		return 'points' === $cost_type ? $amount * self::POINT_VALUE : $amount;
	}

	/**
	 * Whether one game is switched on.
	 *
	 * @param Settings $settings Settings.
	 * @param string   $game     Game.
	 * @return bool
	 */
	private function game_enabled( Settings $settings, string $game ): bool {
		return $settings->bool( 'lottery_' . $game . '_enabled' );
	}
}
