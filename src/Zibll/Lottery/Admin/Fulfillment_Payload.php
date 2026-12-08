<?php
/**
 * Payload for lottery-fulfillment (发货与物流).
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Admin;

use Sakura\ImageOptimizer\Admin\Layout;
use Sakura\ImageOptimizer\Admin\Payload_Contract;
use Sakura\ImageOptimizer\Admin\Shell;
use Sakura\ImageOptimizer\Admin\UI\Media_Picker;
use Sakura\ImageOptimizer\Admin\UI\Page;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;

/**
 * The fulfilment queue: physical prizes waiting for a parcel, virtual prizes
 * waiting for a hand-over, and the winner's claim behind each of them.
 */
final class Fulfillment_Payload {

	/**
	 * Build the island payload.
	 *
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$page = array(
			'id'       => 'lottery-fulfillment',
			'module'   => 'lottery',
			'tab'      => 'fulfillment',
			'eyebrow'  => __( '子比抽奖中心 / 发货与物流', 'sakura-imgopt' ),
			'title'    => __( '发货与物流', 'sakura-imgopt' ),
			'lede'     => __( '实物奖品在这里填运单发货，虚拟奖品在这里把账号或兑换码交给中奖用户；领取信息点开即可查看和复制。', 'sakura-imgopt' ),
			'island'   => true,
			'skeleton' => array( 'kpis' => 5, 'kpi' => 88, 'cards' => array( 'fulfillment' ) ),
		);

		$queue = array(
			'items'    => array(),
			'total'    => 0,
			'pages'    => 0,
			'page'     => 1,
			'per_page' => 20,
			'stats'    => array(
				'pending_ship'    => 0,
				'pending_deliver' => 0,
				'shipped'         => 0,
				'awaiting_user'   => 0,
				'fulfilled'       => 0,
				'today_shipped'   => 0,
				'cancelled'       => 0,
			),
		);

		global $wpdb;
		if ( $wpdb instanceof \wpdb ) {
			$queue = Context::create( $wpdb )->fulfillment_service()->queue( array( 'status' => 'open', 'per_page' => 20 ) );
		}

		$cards = array(
			array(
				'id'          => 'fulfillment',
				'kicker'      => 'Fulfillment',
				'title'       => __( '待处理队列', 'sakura-imgopt' ),
				'description' => __( '按状态、类型与时间筛选；每一行的操作由记录状态决定，没提交领取信息的记录不会出现发货按钮。', 'sakura-imgopt' ),
				'queue'       => $queue,
				'express'     => self::express_companies(),
				'placement'   => Layout::card( 'lottery-fulfillment', 'fulfillment' ),
				'wide'        => true,
			),
		);

		$rest          = Payload_Contract::rest_for( rest_url( 'sakura-tools/v1/zibll/lottery/fulfillment' ), 'lottery-fulfillment' );
		$rest['media'] = Media_Picker::rest();

		return array(
			'version' => defined( 'SAKURA_TOOLS_VERSION' ) ? (string) SAKURA_TOOLS_VERSION : '0',
			'page'    => $page,
			'head'    => Page::head_data( $page ),
			'chrome'  => Shell::header_data( 'lottery', 'fulfillment' ),
			'cards'   => $cards,
			'strings' => self::strings(),
			'rest'    => $rest,
			// 代充凭证直接复用插件的文件柜（与奖池奖品图、套餐图标同一个选择器）。
			'data'    => array(
				'mediaLook'    => Media_Picker::look(),
				'mediaPolicy'  => Media_Picker::policy(),
				'mediaStrings' => Media_Picker::strings(),
				'mediaExpand'  => Media_Picker::expand(),
				'mediaIcons'   => Media_Picker::icons(),
			),
		);
	}

	/**
	 * Page copy.
	 *
	 * @return array<string,mixed>
	 */
	public static function strings(): array {
		return array_merge(
			Ledger_Strings::common(),
			array(
				'statusOpen'         => __( '待处理', 'sakura-imgopt' ),
				'statusPendingClaim' => __( '待用户领取', 'sakura-imgopt' ),
				'statusManualPending' => __( '待用户提交', 'sakura-imgopt' ),
				'statusClaimSubmitted' => __( '待发货 / 待发放', 'sakura-imgopt' ),
				'statusShipped'      => __( '已发货', 'sakura-imgopt' ),
				'statusFulfilled'    => __( '已完成', 'sakura-imgopt' ),
				'statusCancelled'    => __( '已取消', 'sakura-imgopt' ),
				'typePhysical'       => __( '实物', 'sakura-imgopt' ),
				'typeVirtual'        => __( '虚拟', 'sakura-imgopt' ),
				'statPendingShip'    => __( '待发货', 'sakura-imgopt' ),
				'statPendingDeliver' => __( '待发放', 'sakura-imgopt' ),
				'statShipped'        => __( '已发货待到货', 'sakura-imgopt' ),
				'statAwaitingUser'   => __( '待用户提交', 'sakura-imgopt' ),
				'statFulfilled'      => __( '已完成', 'sakura-imgopt' ),
				'statToday'          => __( '今日发货', 'sakura-imgopt' ),
				'statNoteShip'       => __( '实物，等填运单', 'sakura-imgopt' ),
				'statNoteDeliver'    => __( '虚拟，等发放', 'sakura-imgopt' ),
				'statNoteShipped'    => __( '运输中，等签收', 'sakura-imgopt' ),
				'statNoteUser'       => __( '等用户填信息', 'sakura-imgopt' ),
				'statNoteDone'       => __( '全部处理完', 'sakura-imgopt' ),
				'statNoteToday'      => __( '今天发出的包裹', 'sakura-imgopt' ),
				'prize'              => __( '奖品', 'sakura-imgopt' ),
				'claimInfo'          => __( '领取信息', 'sakura-imgopt' ),
				'claimSubmitted'     => __( '已提交', 'sakura-imgopt' ),
				'claimMissing'       => __( '未提交', 'sakura-imgopt' ),
				'claimWaiting'       => __( '等待用户提交', 'sakura-imgopt' ),
				'keyword'            => __( '关键词', 'sakura-imgopt' ),
				'keywordHint'        => __( '奖品名称或请求号', 'sakura-imgopt' ),
				'viewInfo'           => __( '查看信息', 'sakura-imgopt' ),
				'shipAction'         => __( '发货', 'sakura-imgopt' ),
				'deliverAction'      => __( '发放', 'sakura-imgopt' ),
				'completeAction'     => __( '确认签收', 'sakura-imgopt' ),
				'cancelAction'       => __( '取消', 'sakura-imgopt' ),
				'emptyQueue'         => __( '队列里没有需要处理的记录。', 'sakura-imgopt' ),
				'waitingUser'        => __( '等用户提交', 'sakura-imgopt' ),
				'waitingAdmin'       => __( '等我们处理', 'sakura-imgopt' ),
				'waitingTransit'     => __( '运输中', 'sakura-imgopt' ),
				'waitingDone'        => __( '已结束', 'sakura-imgopt' ),
				'claimTitle'         => __( '领取信息', 'sakura-imgopt' ),
				'claimEmpty'         => __( '用户还没有提交领取信息。', 'sakura-imgopt' ),
				'claimBroken'        => __( '领取信息无法解密，请让用户重新提交。', 'sakura-imgopt' ),
				'copy'               => __( '复制', 'sakura-imgopt' ),
				'copied'             => __( '已复制', 'sakura-imgopt' ),
				'copyAll'            => __( '复制全部', 'sakura-imgopt' ),
				'copiedAll'          => __( '已复制全部，直接粘贴给快递或对方即可。', 'sakura-imgopt' ),
				'shipTitle'          => __( '填写发货信息', 'sakura-imgopt' ),
				'shipBody'           => __( '填写快递公司与运单号；保存后记录变为已发货，并自动通知中奖用户。', 'sakura-imgopt' ),
				'shipCompany'        => __( '快递公司', 'sakura-imgopt' ),
				'shipCompanyPick'    => __( '请选择快递公司', 'sakura-imgopt' ),
				'shipCompanyOther'   => __( '其他（手动填写）', 'sakura-imgopt' ),
				'shipCompanyCustom'  => __( '快递公司名称', 'sakura-imgopt' ),
				'shipNumber'         => __( '运单号', 'sakura-imgopt' ),
				'shipNumberInput'    => __( '请输入或粘贴运单号', 'sakura-imgopt' ),
				'shipNote'           => __( '发货备注（可选）', 'sakura-imgopt' ),
				'shipNoteInput'      => __( '例如：杯垫随包裹一起寄出', 'sakura-imgopt' ),
				'shipSubmit'         => __( '确认发货', 'sakura-imgopt' ),
				'shipMissing'        => __( '请选择快递公司并填写运单号。', 'sakura-imgopt' ),
				'recipient'          => __( '收件信息', 'sakura-imgopt' ),
				'deliverTitle'       => __( '发放虚拟奖品', 'sakura-imgopt' ),
				'deliverBody'        => __( '选择发放方式：兑换码是直接发给用户的卡密；代充是你去对方站点为这个账号完成充值后记录到账说明。保存后记录变为已完成，并自动通知中奖用户。', 'sakura-imgopt' ),
				'deliverMode'        => __( '发放方式', 'sakura-imgopt' ),
				'deliverModeCode'    => __( '兑换码', 'sakura-imgopt' ),
				'deliverModeRecharge' => __( '代充', 'sakura-imgopt' ),
				'deliverModeNote'    => __( '其他说明', 'sakura-imgopt' ),
				'deliverContent'     => __( '发放内容', 'sakura-imgopt' ),
				'deliverContentInput' => __( '例如：腾讯视频月卡激活码 ABCD-1234，或「已为你的 QQ 开通会员」', 'sakura-imgopt' ),
				'deliverCodeLabel'   => __( '兑换码', 'sakura-imgopt' ),
				'deliverCodeInput'   => __( '例如：TV-8899-2026（用户会看到并可一键复制）', 'sakura-imgopt' ),
				'deliverRechargeLabel' => __( '到账说明', 'sakura-imgopt' ),
				'deliverRechargeInput' => __( '例如：已为你的账号充值 1 个月会员', 'sakura-imgopt' ),
				'deliverNoteLabel'   => __( '发放说明', 'sakura-imgopt' ),
				'deliverNoteInput'   => __( '例如：已通过站内信发送卡密，请查收', 'sakura-imgopt' ),
				'deliverNote'        => __( '备注（可选）', 'sakura-imgopt' ),
				'proofLabel'         => __( '充值凭证（可选）', 'sakura-imgopt' ),
				'proofHint'          => __( '代充成功截图或订单截图，从文件柜里选一张；中奖用户可以在抽奖中心看到。', 'sakura-imgopt' ),
				'proofPick'          => __( '选择图片', 'sakura-imgopt' ),
				'proofReplace'       => __( '更换图片', 'sakura-imgopt' ),
				'proofRemove'        => __( '移除', 'sakura-imgopt' ),
				'proofTitle'         => __( '充值凭证', 'sakura-imgopt' ),
				'deliverSubmit'      => __( '确认发放', 'sakura-imgopt' ),
				'deliverMissing'     => __( '请填写这一项后再确认发放。', 'sakura-imgopt' ),
				'trackingTitle'      => __( '物流信息', 'sakura-imgopt' ),
				'trackingCarrier'    => __( '快递公司', 'sakura-imgopt' ),
				'trackingNumber'     => __( '运单号', 'sakura-imgopt' ),
				'trackingShippedAt'  => __( '发货时间', 'sakura-imgopt' ),
				'trackingNote'       => __( '发货备注', 'sakura-imgopt' ),
				'deliveryTitle'      => __( '发放记录', 'sakura-imgopt' ),
				'deliveryContent'    => __( '发放内容', 'sakura-imgopt' ),
				'updated'            => __( '已更新，队列已刷新。', 'sakura-imgopt' ),
				'confirmCancelTitle' => __( '取消这条记录？', 'sakura-imgopt' ),
				'confirmCancelBody'  => __( '取消后用户端显示已取消，且不会自动补发。', 'sakura-imgopt' ),
				'confirmCompleteTitle' => __( '确认已经签收？', 'sakura-imgopt' ),
				'confirmCompleteBody'  => __( '确认后记录变为已完成，本次发货流程结束。', 'sakura-imgopt' ),
				'ok'                 => __( '成功', 'sakura-imgopt' ),
			)
		);
	}

	/**
	 * Carrier list for the shipping dialog.
	 *
	 * Reads the theme list when zibll is active (it carries the carrier codes the
	 * theme's own tracking query understands) and falls back to the shared list so
	 * the dialog still works on a bare install.
	 *
	 * @return array<int,array{code:string,name:string}>
	 */
	private static function express_companies(): array {
		$list = array();

		// String callables keep this decoupled from the theme class existing at
		// static-analysis time; zibll ships it, a bare install does not.
		if ( class_exists( '\Express_Class' ) && is_callable( array( '\Express_Class', 'getExpressList' ) ) ) {
			$theme = (array) call_user_func( array( '\Express_Class', 'getExpressList' ) );
			foreach ( $theme as $code => $name ) {
				$list[] = array( 'code' => (string) $code, 'name' => wp_strip_all_tags( (string) $name ) );
			}
		}

		if ( ! $list ) {
			$fallback = array(
				'shunfeng'       => __( '顺丰速运', 'sakura-imgopt' ),
				'yuantong'       => __( '圆通速递', 'sakura-imgopt' ),
				'zhongtong'      => __( '中通快递', 'sakura-imgopt' ),
				'shentong'       => __( '申通快递', 'sakura-imgopt' ),
				'yunda'          => __( '韵达快递', 'sakura-imgopt' ),
				'ems'            => 'EMS',
				'jd'             => __( '京东物流', 'sakura-imgopt' ),
				'jitu'           => __( '极兔速递', 'sakura-imgopt' ),
				'debangwuliu'    => __( '德邦物流', 'sakura-imgopt' ),
				'youzhengguonei' => __( '邮政包裹', 'sakura-imgopt' ),
				'baishiwuliu'    => __( '百世快递', 'sakura-imgopt' ),
			);
			foreach ( $fallback as $code => $name ) {
				$list[] = array( 'code' => (string) $code, 'name' => $name );
			}
		}

		return $list;
	}
}
