<?php
/**
 * Copy for the shared activity-window dialog.
 *
 * The dialog itself is one React component (`assets/ui/src/lottery/datetime.jsx`)
 * used by two different controls: the rules card stores the activity window and
 * the records / audit pages use it as a custom time filter. Keeping the wording
 * here means the two pages cannot drift apart, and a new key only has to be
 * translated once.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Admin;

/**
 * Strings consumed by the `datetime_range` field and its dialog.
 */
final class Datetime_Strings {

	/**
	 * Window-dialog copy shared by every caller.
	 *
	 * The title is the one value callers usually override: the rules card calls
	 * it an activity window, the ledger pages call it a custom filter.
	 *
	 * @return array<string,mixed>
	 */
	public static function window(): array {
		return array(
			'windowOpen'          => __( '选择活动时间', 'sakura-imgopt' ),
			'windowKicker'        => __( '时间窗', 'sakura-imgopt' ),
			'windowTitle'         => __( '活动时间窗', 'sakura-imgopt' ),
			'windowHint'          => __( '先选开始，再选结束；也可以填天数直接算出结束时间。只填一侧表示那一侧不限。', 'sakura-imgopt' ),
			'windowStart'         => __( '开始', 'sakura-imgopt' ),
			'windowEnd'           => __( '结束', 'sakura-imgopt' ),
			'windowUnlimited'     => __( '不限', 'sakura-imgopt' ),
			'windowUnlimitedTime' => __( '不限时间', 'sakura-imgopt' ),
			/* translators: %s: number of days in the selected window. */
			'windowTotal'         => __( '共 %s 天', 'sakura-imgopt' ),
			'windowApply'         => __( '应用', 'sakura-imgopt' ),
			'windowCancel'        => __( '取消', 'sakura-imgopt' ),
			'windowClear'         => __( '清空', 'sakura-imgopt' ),
			'windowNow'           => __( '现在', 'sakura-imgopt' ),
			'windowDays'          => __( '持续天数', 'sakura-imgopt' ),
			'windowDayUnit'       => __( '天', 'sakura-imgopt' ),
			'windowDaysHint'      => __( '先选开始时间，结束时间会按天数自动算出。', 'sakura-imgopt' ),
			'windowPresets'       => __( '快捷天数', 'sakura-imgopt' ),
			'windowHour'          => __( '小时', 'sakura-imgopt' ),
			'windowMinute'        => __( '分钟', 'sakura-imgopt' ),
			'windowPrev'          => __( '上个月', 'sakura-imgopt' ),
			'windowNext'          => __( '下个月', 'sakura-imgopt' ),
			/* translators: 1: year, 2: month, 3: day of month (aria-label). */
			'windowDayAria'       => __( '%1$s年%2$s月%3$s日', 'sakura-imgopt' ),
			'windowWeek'          => array(
				__( '日', 'sakura-imgopt' ),
				__( '一', 'sakura-imgopt' ),
				__( '二', 'sakura-imgopt' ),
				__( '三', 'sakura-imgopt' ),
				__( '四', 'sakura-imgopt' ),
				__( '五', 'sakura-imgopt' ),
				__( '六', 'sakura-imgopt' ),
			),
		);
	}
}
