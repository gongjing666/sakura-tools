<?php
/**
 * Payload for lottery-audit (审计日志).
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Admin;

use Sakura\ImageOptimizer\Admin\Layout;
use Sakura\ImageOptimizer\Admin\Payload_Contract;
use Sakura\ImageOptimizer\Admin\Shell;
use Sakura\ImageOptimizer\Admin\UI\Page;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;

/**
 * Audit ledger, filters, pagination and context detail.
 */
final class Audit_Payload {

	/**
	 * Build the island payload.
	 *
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$page = array(
			'id'       => 'lottery-audit',
			'module'   => 'lottery',
			'tab'      => 'audit',
			'eyebrow'  => __( '子比抽奖中心 / 审计日志', 'sakura-imgopt' ),
			'title'    => __( '审计日志', 'sakura-imgopt' ),
			'lede'     => __( '定位抽奖、扣除、发放与后台操作中的异常事件；上下文只在查看详情时读取。', 'sakura-imgopt' ),
			'island'   => true,
			'skeleton' => array( 'cards' => array( 'audit' ) ),
		);

		$audit = array(
			'items'    => array(),
			'total'    => 0,
			'pages'    => 1,
			'page'     => 1,
			'per_page' => 50,
			'stats'    => array( 'filtered' => 0, 'successes' => 0, 'failures' => 0, 'failure_rate' => 0, 'event_types' => 0 ),
		);

		global $wpdb;
		if ( $wpdb instanceof \wpdb ) {
			$audit = Context::create( $wpdb )->records_service()->audit_list( array( 'range' => '7d' ) );
		}

		$cards = array(
			array(
				'id'          => 'audit',
				'kicker'      => 'Audit',
				'title'       => __( '筛选与统计', 'sakura-imgopt' ),
				'description' => __( '按事件、状态、用户与请求号筛选；抽奖、发奖、棋盘保存与环境修复都会留下审计行。', 'sakura-imgopt' ),
				'audit'       => $audit,
				'placement'   => Layout::card( 'lottery-audit', 'audit' ),
				'wide'        => true,
			),
		);

		$rest          = Payload_Contract::rest_for( rest_url( 'sakura-tools/v1/zibll/lottery/audit' ), 'lottery-audit' );
		$rest['audit'] = esc_url_raw( rest_url( 'sakura-tools/v1/zibll/lottery/audit' ) );

		return array(
			'version' => defined( 'SAKURA_TOOLS_VERSION' ) ? (string) SAKURA_TOOLS_VERSION : '0',
			'page'    => $page,
			'head'    => Page::head_data( $page ),
			'chrome'  => Shell::header_data( 'lottery', 'audit' ),
			'cards'   => $cards,
			'strings' => Ledger_Strings::audit(),
			'rest'    => $rest,
		);
	}
}
