<?php
/**
 * Shared copy for the lottery records and audit pages.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Admin;

use Sakura\ImageOptimizer\Admin\UI\Modal;

/**
 * Copy shared by both ledger pages.
 */
final class Ledger_Strings {

	/**
	 * Shared copy.
	 *
	 * @return array<string,mixed>
	 */
	public static function common(): array {
		return array(
			'empty'          => __( '暂无记录', 'sakura-imgopt' ),
			'filter'         => __( '查询', 'sakura-imgopt' ),
			'reset'          => __( '重置', 'sakura-imgopt' ),
			'first'          => __( '首页', 'sakura-imgopt' ),
			'prev'           => __( '上一页', 'sakura-imgopt' ),
			'next'           => __( '下一页', 'sakura-imgopt' ),
			'last'           => __( '末页', 'sakura-imgopt' ),
			'jumpTo'         => __( '跳至', 'sakura-imgopt' ),
			'jump'           => __( '跳转', 'sakura-imgopt' ),
			/* translators: 1: current page, 2: total pages, 3: total rows. */
			'pageOf'         => __( '第 %1$s / %2$s 页，共 %3$s 条', 'sakura-imgopt' ),
			/* translators: %s: total rows. */
			'total'          => __( '共 %s 条', 'sakura-imgopt' ),
			'range'          => __( '时间范围', 'sakura-imgopt' ),
			'all'            => __( '全部', 'sakura-imgopt' ),
			'perPage'        => __( '每页显示', 'sakura-imgopt' ),
			'per20'          => __( '20 条', 'sakura-imgopt' ),
			'per50'          => __( '50 条', 'sakura-imgopt' ),
			'per100'         => __( '100 条', 'sakura-imgopt' ),
			'match'          => __( '当前条件匹配', 'sakura-imgopt' ),
			'rows'           => __( '条', 'sakura-imgopt' ),
			'currentFilter'  => __( '当前查询条件', 'sakura-imgopt' ),
			'byCurrent'      => __( '按当前条件', 'sakura-imgopt' ),
			'statsLabel'     => __( '当前筛选统计', 'sakura-imgopt' ),
			'results'        => __( '查询结果', 'sakura-imgopt' ),
			/* translators: 1: first row, 2: last row, 3: total rows. */
			'showing'        => __( '显示第 %1$s–%2$s 条，共 %3$s 条', 'sakura-imgopt' ),
			'sortNote'       => __( '按创建时间、记录 ID 倒序', 'sakura-imgopt' ),
			'timeRequest'    => __( '时间 / 请求', 'sakura-imgopt' ),
			'time'           => __( '时间', 'sakura-imgopt' ),
			'request'        => __( '请求号', 'sakura-imgopt' ),
			'user'           => __( '用户', 'sakura-imgopt' ),
			'status'         => __( '状态', 'sakura-imgopt' ),
			'action'         => __( '操作', 'sakura-imgopt' ),
			'type'           => __( '类型', 'sakura-imgopt' ),
			'message'        => __( '内容', 'sakura-imgopt' ),
			'context'        => __( '上下文', 'sakura-imgopt' ),
			'detail'         => __( '查看详情', 'sakura-imgopt' ),
			'detailTitle'    => __( '审计详情', 'sakura-imgopt' ),
			'close'          => __( '关闭', 'sakura-imgopt' ),
			'closeLabel'     => __( '关闭', 'sakura-imgopt' ),
			'searchUser'     => __( '用户 ID、登录名或昵称', 'sakura-imgopt' ),
			'searchRequest'  => __( '请求号或前缀', 'sakura-imgopt' ),
			'labelToday'     => __( '今天', 'sakura-imgopt' ),
			'label7d'        => __( '近 7 天', 'sakura-imgopt' ),
			'label30d'       => __( '近 30 天', 'sakura-imgopt' ),
			'labelAll'       => __( '全部时间', 'sakura-imgopt' ),
			'labelCustom'    => __( '自定义', 'sakura-imgopt' ),
			'ok'             => __( '成功', 'sakura-imgopt' ),
			'warn'           => __( '警告', 'sakura-imgopt' ),
			'bad'            => __( '失败', 'sakura-imgopt' ),
			'networkFailed'  => __( '网络请求失败，服务器没有响应。', 'sakura-imgopt' ),
			/* translators: %d: HTTP status code. */
			'serverFailed'   => __( '服务器返回 %d，请稍后重试。', 'sakura-imgopt' ),
			'confirm'        => __( '确认', 'sakura-imgopt' ),
			'cancel'         => __( '取消', 'sakura-imgopt' ),
			'button'         => __( '知道了', 'sakura-imgopt' ),
			'closeIcon'      => Modal::close_icon(),
			'mascot'         => Modal::mascot(),
			/*
			 * 中奖记录 / 审计日志把活动时间窗弹窗当作「自定义时间范围」筛选：
			 * 一个弹窗同时选开始与结束。文案与规则页共用，只覆盖标题与 kicker。
			 */
			'windowKicker'   => __( '时间范围', 'sakura-imgopt' ),
			'windowTitle'    => __( '自定义时间范围', 'sakura-imgopt' ),
		) + Datetime_Strings::window();
	}

	/**
	 * Winning-record copy.
	 *
	 * @return array<string,mixed>
	 */
	public static function records(): array {
		return array_merge(
			self::common(),
			array(
				'filtered'          => __( '筛选结果', 'sakura-imgopt' ),
				'normal'            => __( '正常记录', 'sakura-imgopt' ),
				'anomaly'           => __( '异常记录', 'sakura-imgopt' ),
				'anomalyRate'       => __( '异常率', 'sakura-imgopt' ),
				'pending'           => __( '待人工处理', 'sakura-imgopt' ),
				'anomalyNote'       => __( '失败或存在错误', 'sakura-imgopt' ),
				'pendingNote'       => __( '领取 / 发货 / 发放', 'sakura-imgopt' ),
				'onlyAnomaly'       => __( '只看异常', 'sakura-imgopt' ),
				'grant'             => __( '标记已发放', 'sakura-imgopt' ),
				'fail'              => __( '标记失败', 'sakura-imgopt' ),
				'cancelAction'      => __( '取消', 'sakura-imgopt' ),
				'updated'           => __( '记录已更新。', 'sakura-imgopt' ),
				'failed'            => __( '操作失败，请重试。', 'sakura-imgopt' ),
				'transitionInvalid' => __( '当前状态不允许这个流转。', 'sakura-imgopt' ),
				'confirmTitle'      => __( '确认状态流转？', 'sakura-imgopt' ),
				'confirmBody'       => __( '人工处理会更新请求与审计日志，且不会自动补发资产。请确认线下已处理或已放弃。', 'sakura-imgopt' ),
				'game'              => __( '玩法', 'sakura-imgopt' ),
				'prize'             => __( '奖品', 'sakura-imgopt' ),
				'cost'              => __( '消耗', 'sakura-imgopt' ),
				'gameWheel'         => __( '轮盘', 'sakura-imgopt' ),
				'gameScratch'       => __( '刮刮乐', 'sakura-imgopt' ),
				'gameDice'          => __( '骰子', 'sakura-imgopt' ),
				'statusPendingClaim' => __( '待领取', 'sakura-imgopt' ),
				'statusProcessing'   => __( '处理中', 'sakura-imgopt' ),
				'statusCardReady'    => __( '卡密已发放', 'sakura-imgopt' ),
				'statusCouponPending' => __( '优惠券处理中', 'sakura-imgopt' ),
				'statusCouponReady'  => __( '优惠码已生成', 'sakura-imgopt' ),
				'statusClaimSubmitted' => __( '领取已提交', 'sakura-imgopt' ),
				'statusManualPending' => __( '待人工', 'sakura-imgopt' ),
				'statusAwarded'     => __( '已发放', 'sakura-imgopt' ),
				'statusFulfilled'   => __( '完成', 'sakura-imgopt' ),
				'statusFailed'      => __( '失败', 'sakura-imgopt' ),
				'statusCancelled'   => __( '已取消', 'sakura-imgopt' ),
				'statusShipped'     => __( '已发货', 'sakura-imgopt' ),
				'typePoints'        => __( '积分', 'sakura-imgopt' ),
				'typeBalance'       => __( '余额', 'sakura-imgopt' ),
				'typeCard'          => __( '卡密', 'sakura-imgopt' ),
				'typeVirtual'       => __( '虚拟', 'sakura-imgopt' ),
				'typePhysical'      => __( '实物', 'sakura-imgopt' ),
				'typeCoupon'        => __( '优惠券', 'sakura-imgopt' ),
			)
		);
	}

	/**
	 * Audit copy.
	 *
	 * @return array<string,mixed>
	 */
	public static function audit(): array {
		return array_merge(
			self::common(),
			array(
				'filtered'         => __( '筛选结果', 'sakura-imgopt' ),
				'successes'        => __( '成功事件', 'sakura-imgopt' ),
				'failures'         => __( '失败事件', 'sakura-imgopt' ),
				'failureRate'      => __( '失败率', 'sakura-imgopt' ),
				'eventTypes'       => __( '事件类型', 'sakura-imgopt' ),
				'needsReview'      => __( '需要核查', 'sakura-imgopt' ),
				'currentRange'     => __( '当前结果范围', 'sakura-imgopt' ),
				'businessEvents'   => __( '业务事件', 'sakura-imgopt' ),
				'event'            => __( '事件类型', 'sakura-imgopt' ),
				'eventPlaceholder' => __( '事件类型或关键字', 'sakura-imgopt' ),
				'userRequest'      => __( '用户 / 请求', 'sakura-imgopt' ),
			)
		);
	}
}
