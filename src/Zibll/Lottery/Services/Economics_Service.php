<?php
/**
 * Pure expected-value and economic self-check math.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

/**
 * Expected payout, fungible value and the pass/fail report.
 *
 * Inputs are plain arrays so the service stays independent of the database and
 * of the shipped prize defaults.
 */
final class Economics_Service {

	/**
	 * Yuan value of one point.
	 *
	 * @var float
	 */
	private float $point_value;

	/**
	 * Store the conversion rate only.
	 *
	 * @param float $point_value Yuan per point.
	 */
	public function __construct( float $point_value = 0.01 ) {
		$this->point_value = $point_value;
	}

	/**
	 * Expected value of one pool.
	 *
	 * Items are arrays with type, value, weight and an optional assumed_value
	 * for non-fungible prizes.
	 *
	 * @param array<int,array<string,mixed>> $items Pool items.
	 * @param float                          $cost  Draw cost in yuan.
	 * @return array{points:float,balance:float,assets:float,fungible:float,total:float,cost:float,rate:float,weight:int}
	 */
	public function expected( array $items, float $cost ): array {
		$total = 0;
		foreach ( $items as $item ) {
			$total += (int) ( $item['weight'] ?? 0 );
		}

		$points  = 0.0;
		$balance = 0.0;
		$assets  = 0.0;
		if ( $total > 0 ) {
			foreach ( $items as $item ) {
				$share = (int) ( $item['weight'] ?? 0 ) / $total;
				$type  = (string) ( $item['type'] ?? '' );
				if ( 'points' === $type ) {
					$points += $share * (float) ( $item['value'] ?? 0 );
				} elseif ( 'balance' === $type ) {
					$balance += $share * (float) ( $item['value'] ?? 0 );
				} elseif ( isset( $item['assumed_value'] ) ) {
					$assets += $share * (float) $item['assumed_value'];
				}
			}
		}

		$fungible = ( $points * $this->point_value ) + $balance;
		$value    = $fungible + $assets;

		return array(
			'points'   => $points,
			'balance'  => $balance,
			'assets'   => $assets,
			'fungible' => $fungible,
			'total'    => $value,
			'cost'     => $cost,
			'rate'     => $cost > 0 ? $value / $cost : 0.0,
			'weight'   => $total,
		);
	}

	/**
	 * Convert one board simulation into the same shape.
	 *
	 * @param array{rolls:int,points:float,balance:float,tiles:array<int,int>} $sim    Simulation result.
	 * @param float                                                            $cost   Draw cost in yuan.
	 * @param string                                                           $source saved_board|shipped_definition.
	 * @return array<string,mixed>
	 */
	public function board_expected( array $sim, float $cost, string $source = 'saved_board' ): array {
		$value = ( (float) $sim['points'] * $this->point_value ) + (float) $sim['balance'];

		return array(
			'rolls'    => (int) $sim['rolls'],
			'points'   => (float) $sim['points'],
			'balance'  => (float) $sim['balance'],
			'assets'   => 0.0,
			'fungible' => $value,
			'total'    => $value,
			'cost'     => $cost,
			'rate'     => $cost > 0 ? $value / $cost : 0.0,
			'source'   => $source,
			'tiles'    => isset( $sim['tiles'] ) ? (array) $sim['tiles'] : array(),
		);
	}

	/**
	 * Economic self-check across pools and the board.
	 *
	 * @param array<string,array<string,mixed>> $games Expected values per game.
	 * @param array<string,mixed>               $board Board expected value.
	 * @param float                             $cost  Draw cost in yuan.
	 * @param int                               $rolls Board rolls used.
	 * @return array{cost:float,rolls:int,games:array<string,array<string,mixed>>,board:array<string,mixed>,issues:array<int,string>,pass:bool}
	 */
	public function report( array $games, array $board, float $cost, int $rolls ): array {
		$report = array(
			'cost'   => $cost,
			'rolls'  => $rolls,
			'games'  => $games,
			'board'  => $board,
			'issues' => array(),
			'pass'   => true,
		);

		foreach ( $games as $game => $data ) {
			if ( (float) $data['rate'] >= 1.0 ) {
				$report['issues'][] = sprintf(
					/* translators: 1: game key, 2: return rate percent. */
					__( '%1$s：总期望返还率 %2$.1f%% 不低于 100%%，抽奖本身在净亏，可被无限刷取。', 'sakura-imgopt' ),
					(string) $game,
					(float) $data['rate'] * 100
				);
			}
			if ( (float) $data['fungible'] >= (float) $data['cost'] ) {
				$report['issues'][] = sprintf(
					/* translators: 1: game key, 2: fungible value, 3: cost. */
					__( '%1$s：可流通期望 %2$.4f 元不低于单次成本 %3$.2f 元，玩家可把钱换回来反复刷。', 'sakura-imgopt' ),
					(string) $game,
					(float) $data['fungible'],
					(float) $data['cost']
				);
			}
		}

		if ( (float) $board['rate'] >= 1.0 ) {
			$report['issues'][] = sprintf(
				/* translators: 1: return rate percent, 2: rolls. */
				__( '骰子棋盘：实测返还率 %1$.1f%%（%2$d 次仿真）不低于 100%%，可被无限刷取。', 'sakura-imgopt' ),
				(float) $board['rate'] * 100,
				$rolls
			);
		}

		$report['pass'] = ! $report['issues'];

		return $report;
	}
}
