<?php
/**
 * Payload for lottery-economics.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Admin;

use Sakura\ImageOptimizer\Admin\Layout;
use Sakura\ImageOptimizer\Admin\Payload_Contract;
use Sakura\ImageOptimizer\Admin\Shell;
use Sakura\ImageOptimizer\Admin\UI\Modal;
use Sakura\ImageOptimizer\Admin\UI\Page;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Economics_Report_Service;

/**
 * Expected value, return rate and the board distribution.
 */
final class Economics_Payload {

	/**
	 * Build the island payload.
	 *
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$report = $this->report();
		$games  = is_array( $report['games'] ?? null ) ? $report['games'] : array();

		$page = self::page_meta();
		$page['status'] = self::status( $report );

		$distribution = $this->distribution( $report );

		$cards = array(
			array(
				'id'          => 'econ-games',
				'kicker'      => 'Expected value',
				'title'       => __( '三种玩法的期望与返还率', 'sakura-imgopt' ),
				'description' => __( '成本按「成本类型」换算成元；积分按 0.01 元/分计。物理奖、虚拟奖与卡密没有已知价格，计 0。', 'sakura-imgopt' ),
				'rows'        => $this->game_rows( $games ),
				'issues'      => (array) ( $report['issues'] ?? array() ),
				'pass'        => ! empty( $report['pass'] ),
			),
			array(
				'id'          => 'econ-dice',
				'kicker'      => 'Board simulation',
				'title'       => __( '骰子棋盘', 'sakura-imgopt' ),
				'description' => __( '按已保存的棋盘回放，不写数据库。落点分布可以看出一格被走到的比例。', 'sakura-imgopt' ),
				'rows'        => $this->board_rows( $games['dice'] ?? array() ),
				'distribution' => $distribution,
				'unavailable' => ! empty( $games['dice']['reason'] ) ? (string) $games['dice']['reason'] : '',
				'note'        => array(
					__( '重新测算会重跑 20 万次仿真并刷新缓存；首屏读的是 10 分钟内的缓存结果。', 'sakura-imgopt' ),
				),
			),
		);

		/*
		 * 卡片位置只由 Layout::PAGES 决定；payload 不带 placement 时共享 Card
		 * 退回 span 6，两卡会按自动流并排（本页 2026-12-06 的实际缺陷）。
		 * `order` 与 `cards` 的行号必须描述同一批卡片，LotteryAdminTest 守着。
		 */
		foreach ( $cards as $index => $card ) {
			$placement = Layout::card( 'lottery-economics', (string) $card['id'] );

			if ( null === $placement ) {
				continue;
			}

			$cards[ $index ]['placement'] = $placement;
			$cards[ $index ]['wide']      = 12 === (int) $placement[2];
		}

		$rest = Payload_Contract::rest_for( rest_url( 'sakura-tools/v1/zibll/lottery' ), 'lottery-economics' );
		$rest['economics'] = esc_url_raw( rest_url( 'sakura-tools/v1/zibll/lottery/economics' ) );
		$rest['recalc']    = esc_url_raw( rest_url( 'sakura-tools/v1/zibll/lottery/economics/refresh' ) );

		return array(
			'version' => defined( 'SAKURA_TOOLS_VERSION' ) ? (string) SAKURA_TOOLS_VERSION : '0',
			'page'    => $page,
			'head'    => Page::head_data( $page ),
			'chrome'  => Shell::header_data( 'lottery', 'economics' ),
			'cards'   => $cards,
			'strings' => array(
				'empty'       => __( '暂无数据', 'sakura-imgopt' ),
				'refresh'     => __( '重新测算', 'sakura-imgopt' ),
				'refreshing'  => __( '测算中…', 'sakura-imgopt' ),
				'refreshed'   => __( '已重新测算。', 'sakura-imgopt' ),
				'failed'      => __( '测算失败，请稍后重试。', 'sakura-imgopt' ),
				'ok' => __( '通过', 'sakura-imgopt' ),
								'warn' => __( '待处理', 'sakura-imgopt' ),
								'bad' => __( '未通过', 'sakura-imgopt' ),
								'neutral' => __( '提示', 'sakura-imgopt' ),
								'networkFailed' => __( '网络请求失败，服务器没有响应。', 'sakura-imgopt' ),
								/* translators: %d: HTTP status code. */
								'serverFailed' => __( '服务器返回 %d，请稍后重试。', 'sakura-imgopt' ),
				'rate'        => __( '返还率', 'sakura-imgopt' ),
				'expected'    => __( '期望', 'sakura-imgopt' ),
				'cost'        => __( '成本', 'sakura-imgopt' ),
				'fungible'    => __( '可流通期望', 'sakura-imgopt' ),
				'items'       => __( '有效条目', 'sakura-imgopt' ),
				'rolls'       => __( '仿真次数', 'sakura-imgopt' ),
				'source'      => __( '来源', 'sakura-imgopt' ),
				'issues'      => __( '需要处理', 'sakura-imgopt' ),
				'healthy'     => __( '没有发现净亏风险。', 'sakura-imgopt' ),
				'noBoard'     => __( '还没有可仿真的棋盘：请先在「骰子棋盘」保存至少两格。', 'sakura-imgopt' ),
				'distribution' => __( '落点分布', 'sakura-imgopt' ),
				'index'       => __( '格号', 'sakura-imgopt' ),
				'name'        => __( '名称', 'sakura-imgopt' ),
				'hits'        => __( '次数', 'sakura-imgopt' ),
				'share'       => __( '占比', 'sakura-imgopt' ),
				'gameWheel'   => __( '轮盘', 'sakura-imgopt' ),
				'gameScratch' => __( '刮刮乐', 'sakura-imgopt' ),
				'gameDice'    => __( '骰子', 'sakura-imgopt' ),
				'on'          => __( '已启用', 'sakura-imgopt' ),
				'off'         => __( '已关闭', 'sakura-imgopt' ),
				'closeLabel'  => __( '关闭', 'sakura-imgopt' ),
				'closeIcon'   => Modal::close_icon(),
				'mascot'      => Modal::mascot(),
				'button'      => __( '知道了', 'sakura-imgopt' ),
			),
			'rest'    => $rest,
		);
	}

	/**
	 * Page head for the refresh response.
	 *
	 * @param array<string,mixed> $report Report.
	 * @return array<string,mixed>
	 */
	public static function head_for( array $report ): array {
		$page           = self::page_meta();
		$page['status'] = self::status( $report );

		return Page::head_data( $page );
	}

	/**
	 * Page identity shared by build() and head_for().
	 *
	 * @return array<string,mixed>
	 */
	private static function page_meta(): array {
		return array(
			'id'       => 'lottery-economics',
			'module'   => 'lottery',
			'tab'      => 'economics',
			'eyebrow'  => __( '子比抽奖中心 / 经济自检', 'sakura-imgopt' ),
			'title'    => __( '经济自检', 'sakura-imgopt' ),
			'lede'     => __( '按当前奖池与棋盘估算每次抽奖的成本、期望与返还率。返还率不低于 100%，或可流通期望不低于单次成本，都意味着抽奖本身在净亏。', 'sakura-imgopt' ),
			'island'   => true,
			'skeleton' => array( 'cards' => array( 'econ-games', 'econ-dice' ) ),
		);
	}

	/**
	 * Head status derived from the report.
	 *
	 * @param array<string,mixed> $report Report.
	 * @return array<string,mixed>
	 */
	private static function status( array $report ): array {
		$pass = ! empty( $report['pass'] );

		return array(
			'label' => __( '经济结论', 'sakura-imgopt' ),
			'value' => $pass ? __( '通过', 'sakura-imgopt' ) : __( '需调整', 'sakura-imgopt' ),
			'tone'  => $pass ? 'ok' : 'warn',
			'badge' => array(
				'text' => $pass ? __( '健康', 'sakura-imgopt' ) : __( '有风险', 'sakura-imgopt' ),
				'tone' => $pass ? 'ok' : 'warn',
			),
			'sub'   => sprintf(
				/* translators: 1: generated time, 2: rolls. */
				__( '生成于 %1$s · 棋盘仿真 %2$s 次', 'sakura-imgopt' ),
				(string) ( $report['generated_at'] ?? '—' ),
				number_format_i18n( (int) ( $report['rolls'] ?? 0 ) )
			),
		);
	}
	/**
	 * Card payloads for the refresh response.
	 *
	 * @param array<string,mixed> $report Report.
	 * @return array<string,array<string,mixed>>
	 */
	public function sections( array $report ): array {
		$games = is_array( $report['games'] ?? null ) ? $report['games'] : array();

		return array(
			'econ-games' => array(
				'rows'   => $this->game_rows( $games ),
				'issues' => (array) ( $report['issues'] ?? array() ),
				'pass'   => ! empty( $report['pass'] ),
			),
			'econ-dice'  => array(
				'rows'         => $this->board_rows( $games['dice'] ?? array() ),
				'distribution' => $this->distribution( $report ),
				'unavailable'  => ! empty( $games['dice']['reason'] ) ? (string) $games['dice']['reason'] : '',
			),
		);
	}
	/**
	 * Live report, or an empty shape without a real database.
	 *
	 * @return array<string,mixed>
	 */
	private function report(): array {
		global $wpdb;

		if ( $wpdb instanceof \wpdb ) {
			return ( new Economics_Report_Service( Context::create( $wpdb ) ) )->report();
		}

		return array(
			'generated_at' => '',
			'cost_type'    => 'points',
			'point_value'  => 0.01,
			'rolls'        => 0,
			'games'        => array(),
			'board'        => array(),
			'issues'       => array(),
			'pass'         => true,
		);
	}

	/**
	 * One row per game.
	 *
	 * @param array<string,mixed> $games Games map.
	 * @return array<int,array<string,string>>
	 */
	private function game_rows( array $games ): array {
		$labels = array(
			'wheel'   => __( '轮盘', 'sakura-imgopt' ),
			'scratch' => __( '刮刮乐', 'sakura-imgopt' ),
			'dice'    => __( '骰子棋盘', 'sakura-imgopt' ),
		);
		$rows   = array();

		foreach ( $labels as $game => $label ) {
			$row = is_array( $games[ $game ] ?? null ) ? $games[ $game ] : array();
			if ( ! $row ) {
				$rows[] = array(
					'label' => $label,
					'value' => __( '不可用', 'sakura-imgopt' ),
					'tone'  => 'warn',
					'note'  => 'dice' === $game ? __( '骰子棋盘尚未保存。', 'sakura-imgopt' ) : __( '尚未读取到奖池。', 'sakura-imgopt' ),
				);
				continue;
			}
			if ( 'dice' !== $game && empty( $row['available'] ) ) {
				$rows[] = array(
					'label' => $label,
					'value' => empty( $row['enabled'] ) ? __( '玩法已关闭', 'sakura-imgopt' ) : __( '没有有效条目', 'sakura-imgopt' ),
					'tone'  => 'neutral',
					'note'  => sprintf(
						/* translators: 1: item count, 2: disabled count, 3: zero-stock count. */
						__( '有效条目 %1$d 个 · 停用 %2$d 个 · 零库存 %3$d 个', 'sakura-imgopt' ),
						(int) ( $row['item_count'] ?? 0 ),
						(int) ( $row['disabled'] ?? 0 ),
						(int) ( $row['stock_zero'] ?? 0 )
					),
				);
				continue;
			}

			$rate     = (float) ( $row['rate'] ?? 0 );
			$fungible = (float) ( $row['fungible'] ?? 0 );
			$cost     = (float) ( $row['cost'] ?? 0 );
			$risk     = $rate >= 1.0 || ( $cost > 0 && $fungible >= $cost );

			$rows[] = array(
				'label' => $label,
				'value' => sprintf(
					/* translators: 1: return rate percent, 2: expected value. */
					__( '返还率 %1$s%% · 期望 %2$s 元', 'sakura-imgopt' ),
					number_format_i18n( $rate * 100, 1 ),
					number_format_i18n( $row['total'] ?? 0, 2 )
				),
				'tone'  => $risk ? 'bad' : 'ok',
				'note'  => sprintf(
					/* translators: 1: cost, 2: fungible, 3: rolls or item count. */
					__( '成本 %1$s 元 · 可流通期望 %2$s 元 · %3$s', 'sakura-imgopt' ),
					number_format_i18n( $cost, 2 ),
					number_format_i18n( $fungible, 2 ),
					'dice' === $game
						? sprintf(
							/* translators: %s: roll count. */
							__( '%s 次仿真', 'sakura-imgopt' ),
							number_format_i18n( (int) ( $row['rolls'] ?? 0 ) )
						)
						: sprintf(
							/* translators: %d: item count. */
							__( '%d 个有效条目', 'sakura-imgopt' ),
							(int) ( $row['item_count'] ?? 0 )
						)
				),
			);
		}

		return $rows;
	}

	/**
	 * Board summary rows.
	 *
	 * @param array<string,mixed> $board Board game data.
	 * @return array<int,array<string,string>>
	 */
	private function board_rows( array $board ): array {
		if ( ! $board || empty( $board['available'] ) ) {
			return array(
				array(
					'label' => __( '状态', 'sakura-imgopt' ),
					'value' => __( '不可用', 'sakura-imgopt' ),
					'tone'  => 'warn',
					'note'  => (string) ( $board['reason'] ?? __( '还没有可仿真的棋盘。', 'sakura-imgopt' ) ),
				),
			);
		}

		$rate     = (float) ( $board['rate'] ?? 0 );
		$fungible = (float) ( $board['fungible'] ?? 0 );
		$cost     = (float) ( $board['cost'] ?? 0 );

		return array(
			array(
				'label' => __( '返还率', 'sakura-imgopt' ),
				'value' => number_format_i18n( $rate * 100, 1 ) . '%',
				'tone'  => $rate >= 1.0 ? 'bad' : 'ok',
				'note'  => '',
			),
			array(
				'label' => __( '可流通期望', 'sakura-imgopt' ),
				'value' => number_format_i18n( $fungible, 2 ) . ' ' . __( '元', 'sakura-imgopt' ),
				'tone'  => $cost > 0 && $fungible >= $cost ? 'bad' : 'ok',
				'note'  => sprintf(
					/* translators: %s: draw cost. */
					__( '单次成本 %s 元', 'sakura-imgopt' ),
					number_format_i18n( $cost, 2 )
				),
			),
			array(
				'label' => __( '仿真次数', 'sakura-imgopt' ),
				'value' => number_format_i18n( (int) ( $board['rolls'] ?? 0 ) ),
				'tone'  => 'neutral',
				'note'  => __( '只读回放，不写数据库。', 'sakura-imgopt' ),
			),
			array(
				'label' => __( '棋盘来源', 'sakura-imgopt' ),
				'value' => 'saved_board' === (string) ( $board['source'] ?? '' ) ? __( '已保存棋盘', 'sakura-imgopt' ) : (string) ( $board['source'] ?? '' ),
				'tone'  => 'neutral',
				'note'  => '',
			),
		);
	}

	/**
	 * Merge simulation hit counts with tile names.
	 *
	 * @param array<string,mixed> $report Report.
	 * @return array<int,array<string,mixed>>
	 */
	private function distribution( array $report ): array {
		$board = is_array( $report['board'] ?? null ) ? $report['board'] : array();
		$rows  = is_array( $board['distribution'] ?? null ) ? $board['distribution'] : array();
		if ( ! $rows ) {
			return array();
		}

		$names = array();
		global $wpdb;
		if ( $wpdb instanceof \wpdb ) {
			$data = Context::create( $wpdb )->board_service()->data();
			foreach ( (array) ( $data['tiles'] ?? array() ) as $tile ) {
				$names[ (int) ( $tile['index'] ?? 0 ) ] = (string) ( $tile['name'] ?? '' );
			}
		}

		$out = array();
		foreach ( $rows as $row ) {
			$index = (int) ( $row['index'] ?? 0 );
			$out[] = array(
				'index' => $index,
				'name'  => '' !== ( $names[ $index ] ?? '' ) ? $names[ $index ] : __( '未命名', 'sakura-imgopt' ),
				'hits'  => (int) ( $row['hits'] ?? 0 ),
				'share' => number_format_i18n( (float) ( $row['rate'] ?? 0 ) * 100, 1 ) . '%',
			);
		}

		return $out;
	}
}
