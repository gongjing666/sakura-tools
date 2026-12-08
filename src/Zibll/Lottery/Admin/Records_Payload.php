<?php
/**
 * Payload for lottery-records (中奖记录).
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
 * Winning-record ledger, filters, pagination and manual state transitions.
 */
final class Records_Payload {

	/**
	 * Build the island payload.
	 *
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$page = array(
			'id'       => 'lottery-records',
			'module'   => 'lottery',
			'tab'      => 'records',
			'eyebrow'  => __( '子比抽奖中心 / 中奖记录', 'sakura-imgopt' ),
			'title'    => __( '中奖记录', 'sakura-imgopt' ),
			'lede'     => __( '筛选中奖结果、资产处理状态与待人工发放记录；领取信息和结算大字段只在需要时读取。', 'sakura-imgopt' ),
			'island'   => true,
			'skeleton' => array( 'cards' => array( 'records' ) ),
		);

		$records = array(
			'items'    => array(),
			'total'    => 0,
			'pages'    => 1,
			'page'     => 1,
			'per_page' => 50,
			'stats'    => array( 'filtered' => 0, 'normal' => 0, 'anomaly' => 0, 'anomaly_rate' => 0, 'pending_manual' => 0 ),
		);

		global $wpdb;
		if ( $wpdb instanceof \wpdb ) {
			$records = Context::create( $wpdb )->records_service()->list( array( 'range' => '7d' ) );
		}

		$cards = array(
			array(
				'id'          => 'records',
				'kicker'      => 'Records',
				'title'       => __( '筛选与统计', 'sakura-imgopt' ),
				'description' => __( '按时间、玩法、状态、奖品类型与异常筛选；待人工处理的记录在这里直接标记发放结果。', 'sakura-imgopt' ),
				'records'     => $records,
				'placement'   => Layout::card( 'lottery-records', 'records' ),
				'wide'        => true,
			),
		);

		$rest            = Payload_Contract::rest_for( rest_url( 'sakura-tools/v1/zibll/lottery/records' ), 'lottery-records' );
		$rest['records'] = esc_url_raw( rest_url( 'sakura-tools/v1/zibll/lottery/records' ) );

		return array(
			'version' => defined( 'SAKURA_TOOLS_VERSION' ) ? (string) SAKURA_TOOLS_VERSION : '0',
			'page'    => $page,
			'head'    => Page::head_data( $page ),
			'chrome'  => Shell::header_data( 'lottery', 'records' ),
			'cards'   => $cards,
			'strings' => Ledger_Strings::records(),
			'rest'    => $rest,
		);
	}

}
