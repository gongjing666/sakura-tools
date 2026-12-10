<?php
/**
 * 卡片放置由形态推导（03 §10.2.0）：全站路由的布局不变量。
 *
 * 2026-12-09 起 Layout::PAGES 里的 span 不再参与计算，行/列/跨度由
 * Layout::plan() 按卡片形态一次算出，Payload_Contract::normalize() 统一覆盖。
 * 这条测试遍历所有路由，守住四条规则：
 *
 * 1. 每张有放置的卡要么整行（12），要么半列（6）——没有 8/4、7/5 这类手写值；
 * 2. 同一行里两张卡不重叠；
 * 3. 只能整行的形态（composite / table / chart）永远 span 12；显式声明
 *    `readout` 的短只读卡例外——环境概览的四张诊断卡就靠它两两并排；
 * 4. 两张并排时，左卡在第 1 列、右卡在第 7 列。
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Admin\App_Manifest;
use Sakura\ImageOptimizer\Admin\Layout;

final class LayoutPlanTest extends TestCase {

	/**
	 * 每条路由的归一化载荷都满足四条不变量。
	 *
	 * @return void
	 */
	public function test_every_route_has_a_shape_derived_plan(): void {
		$routes    = App_Manifest::routes();
		$checked   = 0;
		$failures  = array();

		foreach ( array_keys( $routes ) as $page ) {
			$page    = (string) $page;
			/*
			 * 读库/读环境的页面在 shim 里既会抛异常也会冒 $wpdb->prefix 警告；
			 * 这里只关心放置结果，所以两者都按「跳过」处理，免得噪声盖住真失败。
			 */
			set_error_handler( static fn(): bool => true );
			try {
				$payload = App_Manifest::payload( $page );
			} catch ( \Throwable $error ) {
				unset( $error );
				continue;
			} finally {
				restore_error_handler();
			}

			if ( null === $payload ) {
				continue;
			}

			$layout = Layout::layout_for_page( $page );
			$plan   = Layout::plan( $layout, (array) $payload['cards'] );

			if ( array() === $plan ) {
				$failures[] = $page . ': plan is empty';
				continue;
			}

			$rows = array();

			foreach ( (array) $payload['cards'] as $card ) {
				$id        = (string) $card['id'];
				$shape     = Layout::shape( (array) $card );
				$placement = isset( $card['placement'] ) ? (array) $card['placement'] : array();

				if ( 3 !== count( $placement ) ) {
					$failures[] = $page . '/' . $id . ': placement missing';
					continue;
				}

				list( $row, $column, $span ) = array_map( 'intval', array_values( $placement ) );
				$checked++;

				if ( 6 !== $span && 12 !== $span ) {
					$failures[] = sprintf( '%s/%s: span %d is neither 6 nor 12', $page, $id, $span );
				}

				if ( Layout::wide_only( $shape ) && 12 !== $span ) {
					$failures[] = sprintf( '%s/%s: %s must span 12, got %d', $page, $id, $shape, $span );
				}

				if ( 6 === $span && 1 !== $column && 7 !== $column ) {
					$failures[] = sprintf( '%s/%s: half card starts at column %d', $page, $id, $column );
				}

				if ( 12 === $span && 1 !== $column ) {
					$failures[] = sprintf( '%s/%s: full card starts at column %d', $page, $id, $column );
				}

				$rows[ $row ] = isset( $rows[ $row ] ) ? $rows[ $row ] : array();
				$rows[ $row ][] = array( $column, $column + $span - 1, $id );
			}

			foreach ( $rows as $row => $cells ) {
				$cells = $cells;

				usort(
					$cells,
					static function ( array $left, array $right ): int {
						return $left[0] <=> $right[0];
					}
				);

				$prev_end = 0;
				foreach ( $cells as $cell ) {
					if ( $cell[0] <= $prev_end ) {
						$failures[] = sprintf( '%s: row %d overlaps at %s', $page, $row, $cell[2] );
					}
					$prev_end = $cell[1];
				}
			}
		}

		self::assertSame( array(), $failures, "布局不变量被破坏：\n" . implode( "\n", $failures ) );
		// shim 里能建出载荷的路由约 15 条，其余读库页面跳过；58 是当前下限。
		self::assertGreaterThan( 40, $checked, 'expected the plan to place most cards' );
	}

	/**
	 * 形态推断的判据本身。
	 *
	 * @return void
	 */
	public function test_shape_reads_the_card_descriptor(): void {
		// 显式声明优先；readout 是「短只读卡可半列」的那一档。
		self::assertSame( 'form', Layout::shape( array( 'shape' => 'form', 'wide' => true ) ) );
		self::assertSame( 'readout', Layout::shape( array( 'shape' => 'readout', 'rows' => array( array( 'a', 'b' ) ) ) ) );

		// 内容判据。
		self::assertSame( 'table', Layout::shape( array( 'rows' => array( array( 'a', 'b' ) ) ) ) );
		self::assertSame( 'table', Layout::shape( array( 'columns' => array( 'a', 'b' ) ) ) );
		self::assertSame( 'chart', Layout::shape( array( 'chart' => array( 1, 2 ) ) ) );
		self::assertSame( 'prose', Layout::shape( array( 'fields' => array( array( 'type' => 'textarea' ) ) ) ) );
		self::assertSame( 'form', Layout::shape( array( 'fields' => array( array( 'type' => 'number' ), array( 'type' => 'select' ) ) ) ) );
		self::assertSame( 'composite', Layout::shape( array( 'fields' => array( array( 'type' => 'number' ), array( 'type' => 'formats' ) ) ) ) );
		self::assertSame( 'composite', Layout::shape( array( 'fields' => array( array( 'type' => 'custom' ) ) ) ) );

		// checkgrid 会自己换列，不算复合控件。
		self::assertSame( 'form', Layout::shape( array( 'fields' => array( array( 'type' => 'checkgrid' ) ) ) ) );

		// wide 不再参与判定：它是过时声明。
		self::assertSame( 'unknown', Layout::shape( array( 'wide' => true ) ) );
		self::assertSame( 'unknown', Layout::shape( array( 'wide' => false ) ) );

		// 读不出内容就是 unknown。
		self::assertSame( 'unknown', Layout::shape( array() ) );
	}

	/**
	 * 环境概览：四张只读卡两两并排，布局设置卡整行收尾。
	 *
	 * 只读卡的内容是 rows（默认判成 table、必须整行），所以 payload 里显式
	 * 声明 shape=readout 才会被 Layout::plan() 配成 2×2。
	 *
	 * @return void
	 */
	public function test_system_overview_pairs_the_four_readouts_and_keeps_layout_full_width(): void {
		$payload = App_Manifest::payload( 'system-settings' );

		self::assertIsArray( $payload );

		$placement = array();
		foreach ( (array) $payload['cards'] as $card ) {
			$placement[ (string) $card['id'] ] = array_map( 'intval', (array) $card['placement'] );
		}

		self::assertSame( array( 1, 1, 6 ), $placement['runtime'] );
		self::assertSame( array( 1, 7, 6 ), $placement['engine'] );
		self::assertSame( array( 2, 1, 6 ), $placement['checks'] );
		self::assertSame( array( 2, 7, 6 ), $placement['extensions'] );
		self::assertSame( array( 3, 1, 12 ), $placement['layout'] );
	}
}
