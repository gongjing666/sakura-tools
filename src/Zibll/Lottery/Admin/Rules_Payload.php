<?php
/**
 * Payload for lottery-rules.
 *
 * Merges what used to be three separate screens — 活动与参与规则, 玩法动画设置,
 * 安全风控与资产预算 — into six cards: status, campaign, risk, budget,
 * animation, copy.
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
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;

/**
 * Read-only status plus the five settings cards.
 */
final class Rules_Payload {

	/**
	 * Layout id that owns this page's card placement.
	 */
	private const PAGE = 'lottery-rules';

	/**
	 * Build the island payload.
	 *
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$state    = State::center();
		$settings = new Settings();
		$all      = $settings->all();

		$page = array(
			'id'       => 'lottery-rules',
			'module'   => 'lottery',
			'tab'      => 'rules',
			'eyebrow'  => __( '子比抽奖中心 / 活动与规则', 'sakura-imgopt' ),
			'title'    => __( '活动与规则', 'sakura-imgopt' ),
			'lede'     => __( '活动开关与参与规则、三种玩法的动画、六维限流、每日预算与预算并发容错、前台公告与规则。设置按卡保存，写操作走 REST，保存后页面不刷新。', 'sakura-imgopt' ),
			'island'   => true,
			'skeleton' => array( 'cards' => array( 'rules-status', 'rules-copy', 'rules-campaign', 'rules-risk', 'rules-budget', 'rules-animation' ) ),
		);

		$cards = array(
			array(
				'id'          => 'rules-status',
				'kicker'      => 'Overview',
				'title'       => __( '运行状态', 'sakura-imgopt' ),
				'description' => __( '只读摘要：活动是否开放、三种玩法、时间窗、快照与请求计数。', 'sakura-imgopt' ),
				'rows'        => array(
					array(
						'label' => __( '活动状态', 'sakura-imgopt' ),
						'value' => $state['enabled'] ? __( '开放中', 'sakura-imgopt' ) : __( '已关闭', 'sakura-imgopt' ),
						'tone'  => $state['enabled'] ? 'ok' : 'warn',
						'note'  => $state['enabled'] ? '' : __( '关闭后前台仍可访问，抽奖返回「活动暂未开放」。', 'sakura-imgopt' ),
					),
					array(
						'label' => __( '玩法', 'sakura-imgopt' ),
						'value' => $this->games_text( $all ),
						'tone'  => $this->games_on( $all ) ? 'ok' : 'warn',
						'note'  => '',
					),
					array(
						'label' => __( '活动时间窗', 'sakura-imgopt' ),
						'value' => $this->window_text( $state ),
						'tone'  => 'neutral',
						'note'  => __( '留空表示不限时间。', 'sakura-imgopt' ),
					),
					array(
						'label' => __( '当前快照', 'sakura-imgopt' ),
						'value' => $state['snapshot'] > 0 ? '#' . (string) $state['snapshot'] : __( '未发布', 'sakura-imgopt' ),
						'tone'  => $state['snapshot'] > 0 ? 'ok' : 'warn',
						'note'  => $state['snapshot'] > 0 ? '' : __( '保存奖池会自动发布新快照。', 'sakura-imgopt' ),
					),
					array(
						'label' => __( '请求 / 已结算', 'sakura-imgopt' ),
						'value' => (string) $state['requests'] . ' / ' . (string) $state['settled'],
						'tone'  => 'neutral',
						'note'  => '',
					),
					array(
						'label' => __( '每日预算', 'sakura-imgopt' ),
						'value' => sprintf(
							/* translators: 1: points budget, 2: balance budget. */
							__( '%1$s 积分 / %2$s 余额', 'sakura-imgopt' ),
							$this->number_text( (float) $state['budgets']['points'] ),
							$this->number_text( (float) $state['budgets']['balance'] )
						),
						'tone'  => ( (float) $state['budgets']['points'] > 0 && (float) $state['budgets']['balance'] > 0 ) ? 'ok' : 'warn',
						'note'  => __( '预算 0 表示当天不发放这类奖品，不是不限量。', 'sakura-imgopt' ),
					),
				),
			),
			$this->form_card(
				'rules-copy',
				'Copy',
				__( '公告与规则', 'sakura-imgopt' ),
				__( '前台抽奖页顶部展示的公告与规则。', 'sakura-imgopt' ),
				array(
					$this->field( 'lottery_notice', __( '公告', 'sakura-imgopt' ), 'textarea', array( 'rows' => 4, 'hint' => __( '纯文本，保留换行。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_rules', __( '规则', 'sakura-imgopt' ), 'textarea', array( 'rows' => 8, 'hint' => __( '支持安全 HTML（与文章正文同一套过滤）。', 'sakura-imgopt' ) ) ),
				),
				$this->subset( $all, 'copy' ),
				array(
					'save_card' => 'copy',
					// 03 §10.2.0：整宽文本域，单列两段式。
					'layout'    => 'stack',
				)
			),
			$this->form_card(
				'rules-campaign',
				'Campaign',
				__( '活动与参与规则', 'sakura-imgopt' ),
				__( '总开关、三种玩法、时间窗、免费次数、成本与参与限制。', 'sakura-imgopt' ),
				array(
					$this->field( 'lottery_enabled', __( '总开关', 'sakura-imgopt' ), 'toggle', array( 'hint' => __( '关闭后前台仍可访问，抽奖返回「活动暂未开放」。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_wheel_enabled', __( '轮盘', 'sakura-imgopt' ), 'toggle', array( 'hint' => __( '关闭后前台隐藏轮盘入口。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_scratch_enabled', __( '刮刮乐', 'sakura-imgopt' ), 'toggle', array( 'hint' => __( '关闭后前台隐藏刮刮乐入口。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_dice_enabled', __( '骰子', 'sakura-imgopt' ), 'toggle', array( 'hint' => __( '关闭后前台隐藏骰子入口；需要先在「骰子棋盘」配好棋盘。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_window', __( '开始时间~结束时间', 'sakura-imgopt' ), 'datetime_range', array( 'hint' => __( '点右侧按钮打开一个弹窗：先选开始，再选结束；也可以填天数直接算出结束时间。只填一侧表示那一侧不限，按站点时区。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_daily_free_times', __( '每日免费次数', 'sakura-imgopt' ), 'number', array( 'min' => 0, 'max' => 100, 'step' => 1, 'unit' => __( '次', 'sakura-imgopt' ), 'hint' => __( '按自然日、按玩法计算；0 表示不提供免费次数。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_cost_type', __( '成本类型', 'sakura-imgopt' ), 'select', array(
						'options' => $this->choices( array(
							'points'  => __( '积分', 'sakura-imgopt' ),
							'balance' => __( '余额', 'sakura-imgopt' ),
							'none'    => __( '免费', 'sakura-imgopt' ),
						) ),
						'width'   => 'fit',
						'hint'    => __( '决定下方三个「单次消耗」的单位；选「免费」时它们不可用。', 'sakura-imgopt' ),
					) ),
					$this->cost_field( 'lottery_wheel_cost', __( '轮盘单次消耗', 'sakura-imgopt' ) ),
					$this->cost_field( 'lottery_scratch_cost', __( '刮刮乐单次消耗', 'sakura-imgopt' ) ),
					$this->cost_field( 'lottery_dice_cost', __( '骰子单次消耗', 'sakura-imgopt' ) ),
					$this->field( 'lottery_user_win_limit', __( '每人中奖上限', 'sakura-imgopt' ), 'number', array( 'min' => 0, 'max' => 100000, 'step' => 1, 'unit' => __( '次', 'sakura-imgopt' ), 'hint' => __( '三种玩法合并计数，按自然日；0 表示不限。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_allow_repeat', __( '允许重复中奖', 'sakura-imgopt' ), 'toggle', array( 'hint' => __( '关闭后每个奖品每人只中一次；开启时按每个奖池项的「单用户上限」控制。', 'sakura-imgopt' ) ) ),
				),
				$this->subset( $all, 'campaign' ),
				array(
					'save_card' => 'campaign',
					// 03 §10.2.2：12 个短字段在宽卡上四列刚好三行；第一列放宽给
					// 「开始时间~结束时间」，四等分时 273px 会把结束时间截断。
					'cols'          => 4,
					'cols_template' => '1.5fr 1fr 1fr 1fr',
				)
			),
			$this->form_card(
				'rules-risk',
				'Risk',
				__( '安全风控与资产预算', 'sakura-imgopt' ),
				__( '六个限流维度控制并发与刷取；两项每日预算控制当天能发出去多少。', 'sakura-imgopt' ),
				array(
					$this->field( 'lottery_limit_user_2s', __( '同一用户 / 2 秒', 'sakura-imgopt' ), 'number', array( 'min' => 1, 'max' => 5, 'step' => 1, 'unit' => __( '次', 'sakura-imgopt' ), 'hint' => __( '防连点：2 秒内最多抽几次，默认 1。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_limit_user_minute', __( '同一用户 / 分钟', 'sakura-imgopt' ), 'number', array( 'min' => 1, 'max' => 300, 'step' => 1, 'unit' => __( '次', 'sakura-imgopt' ), 'hint' => __( '比 2 秒窗更能压住脚本刷取，默认 20。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_limit_ip_minute', __( '同一 IP / 分钟', 'sakura-imgopt' ), 'number', array( 'min' => 1, 'max' => 3000, 'step' => 1, 'unit' => __( '次', 'sakura-imgopt' ), 'hint' => __( '反向代理场景取最接近代理的公网跳；多级 CDN 需要用 filter 覆盖。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_limit_campaign_second', __( '活动 / 秒', 'sakura-imgopt' ), 'number', array( 'min' => 1, 'max' => 1000, 'step' => 1, 'unit' => __( '次', 'sakura-imgopt' ), 'hint' => __( '整个活动每秒处理量，默认 50；超出排队或 429。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_limit_global_second', __( '全站 / 秒', 'sakura-imgopt' ), 'number', array( 'min' => 1, 'max' => 2000, 'step' => 1, 'unit' => __( '次', 'sakura-imgopt' ), 'hint' => __( '插件所有活动的总闸门，默认 100。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_limit_concurrency', __( '并发租约', 'sakura-imgopt' ), 'number', array( 'min' => 1, 'max' => 500, 'step' => 1, 'unit' => __( '个', 'sakura-imgopt' ), 'hint' => __( '同时在处理中的抽奖上限，超过后排队或拒绝。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_budget_daily_points', __( '每日积分预算', 'sakura-imgopt' ), 'number', array( 'min' => 0, 'max' => 100000000, 'step' => 1, 'unit' => __( '积分', 'sakura-imgopt' ), 'hint' => __( '当天能发出去的积分总量；0 表示当天禁止积分奖。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_budget_daily_balance', __( '每日余额预算', 'sakura-imgopt' ), 'number', array( 'min' => 0, 'max' => 100000000, 'step' => 0.01, 'unit' => __( '元', 'sakura-imgopt' ), 'hint' => __( '当天能发出去的余额总量；0 表示当天禁止余额奖。', 'sakura-imgopt' ) ) ),
				),
				$this->subset( $all, 'risk' ),
				array(
					'save_card' => 'risk',
					'warnings'  => $this->budget_warnings( $all ),
					// 03 §10.2.2：8 个短字段四列两行，刚好排满。
					'cols'      => 4,
				)
			),
			$this->form_card(
				'rules-budget',
				'Budget',
				__( '预算并发与容错', 'sakura-imgopt' ),
				__( '预算分片决定并发上限；锁等待、繁忙重试和抽奖重试决定过载时是排队、降速还是快速失败。默认值适合中小活动，改大前先看说明。', 'sakura-imgopt' ),
				array(
					$this->field(
						'lottery_budget_shards',
						__( '预算分片数', 'sakura-imgopt' ),
						'number',
						array(
							'min'  => 1,
							'max'  => 32,
							'step' => 1,
							'unit' => __( '片', 'sakura-imgopt' ),
							'hint' => __( '默认 8。每片独立行锁，片数越多并发越高，但大额奖励可能跨多片、锁范围也更大；1 等于关闭分片。已有当日预算行不会重排，新设置从下一个自然日生效；尚未产生预算行的新周期会立即按新值创建。', 'sakura-imgopt' ),
						)
					),
					$this->field(
						'lottery_budget_lock_wait_ms',
						__( '分片锁等待', 'sakura-imgopt' ),
						'number',
						array(
							'min'  => 0,
							'max'  => 3000,
							'step' => 10,
							'unit' => __( '毫秒', 'sakura-imgopt' ),
							'hint' => __( '每片行锁的最长排队时间，默认 200ms；0 表示不等待、锁忙立即换下一片。调大可减少「预算繁忙」重试，但单请求尾延迟变长；调小会把等待转成 429 退避。', 'sakura-imgopt' ),
						)
					),
					$this->field(
						'lottery_budget_busy_retry_ms',
						__( '繁忙重试提示', 'sakura-imgopt' ),
						'number',
						array(
							'min'  => 10,
							'max'  => 5000,
							'step' => 10,
							'unit' => __( '毫秒', 'sakura-imgopt' ),
							'hint' => __( '所有分片都忙时返回 429 并携带的 retry_after_ms，默认 50ms。调大可降低密集重试，但用户等待更久；它只影响预算繁忙，不影响普通限流。', 'sakura-imgopt' ),
						)
					),
					$this->field(
						'lottery_draw_retry_attempts',
						__( '抽奖重试次数', 'sakura-imgopt' ),
						'number',
						array(
							'min'  => 1,
							'max'  => 5,
							'step' => 1,
							'unit' => __( '次', 'sakura-imgopt' ),
							'hint' => __( '遇到可重试错误（预算繁忙、死锁、1020 等）时最多执行几次完整抽奖，默认 3；1 表示完全不重试。调高提高成功率，但过载时会放大数据库压力。', 'sakura-imgopt' ),
						)
					),
					$this->field(
						'lottery_draw_retry_backoff_ms',
						__( '重试退避上限', 'sakura-imgopt' ),
						'number',
						array(
							'min'  => 0,
							'max'  => 2000,
							'step' => 10,
							'unit' => __( '毫秒', 'sakura-imgopt' ),
							'hint' => __( '每次重试前随机等待该值的 50%–100%，并按尝试次数指数增长，总上限 5 秒；默认 70ms，0 表示不等待。调大可给数据库恢复窗口，但用户等待更久。', 'sakura-imgopt' ),
						)
					),
				),
				$this->subset( $all, 'budget' ),
				array(
					'save_card' => 'budget',
					// 03 §10.2.2：说明都是整段文字，三列是「还能读」的上限；四列会把
					// 每条说明折成五六行。5 个字段排 3+2，末行留空不拉伸。
					'cols'      => 3,
				)
			),
			$this->form_card(
				'rules-animation',
				'Animation',
				__( '玩法动画设置', 'sakura-imgopt' ),
				__( '开关、时长、样式与降级策略。尊重系统的「减少动态效果」设置。', 'sakura-imgopt' ),
				array(
					$this->field( 'lottery_animation_enabled', __( '启用动画', 'sakura-imgopt' ), 'toggle', array( 'group' => 'general', 'hint' => __( '关闭后三种玩法都直接显示结果。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_respect_reduced_motion', __( '尊重减少动态效果', 'sakura-imgopt' ), 'toggle', array( 'group' => 'general', 'hint' => __( '系统开启减少动态效果时直接展示结果。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_show_skip_animation', __( '显示跳过动画', 'sakura-imgopt' ), 'toggle', array( 'group' => 'general', 'hint' => __( '前台显示「跳过动画」，点一下直接看结果。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_blur_animation_behavior', __( '切换后台时', 'sakura-imgopt' ), 'select', array(
						'group'   => 'general',
						'options' => $this->choices( array(
							'continue' => __( '继续播放', 'sakura-imgopt' ),
							'speedup'  => __( '加速播完', 'sakura-imgopt' ),
							'finish'   => __( '直接完成', 'sakura-imgopt' ),
						) ),
						'width'   => 'fit',
						'hint'    => __( '切到其他标签页时：继续播 / 加速播完 / 直接完成。', 'sakura-imgopt' ),
					) ),
					$this->field( 'lottery_animation_fallback_timeout', __( '动画兜底超时', 'sakura-imgopt' ), 'number', array( 'group' => 'general', 'min' => 200, 'max' => 5000, 'step' => 50, 'unit' => 'ms', 'hint' => __( '超过这个时间强制出结果，防止动画卡住。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_wheel_animation_style', __( '轮盘样式', 'sakura-imgopt' ), 'select', array(
						'group'   => 'wheel',
						'options' => $this->choices( array(
							'classic'  => __( '经典慢停', 'sakura-imgopt' ),
							'fast_slow' => __( '快转慢停', 'sakura-imgopt' ),
							'bounce'   => __( '回弹', 'sakura-imgopt' ),
							'simple'   => __( '简洁', 'sakura-imgopt' ),
							'none'     => __( '无动画', 'sakura-imgopt' ),
						) ),
						'width'   => 'fit',
					) ),
					$this->field( 'lottery_wheel_animation_duration', __( '轮盘时长', 'sakura-imgopt' ), 'number', array( 'group' => 'wheel', 'min' => 500, 'max' => 10000, 'step' => 100, 'unit' => 'ms' ) ),
					$this->field( 'lottery_wheel_rotations', __( '轮盘圈数', 'sakura-imgopt' ), 'number', array( 'group' => 'wheel', 'min' => 3, 'max' => 12, 'step' => 1, 'unit' => __( '圈', 'sakura-imgopt' ), 'hint' => __( '圈数越多转得越久，默认 6。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_wheel_bounce', __( '轮盘回弹', 'sakura-imgopt' ), 'toggle', array( 'group' => 'wheel' ) ),
					$this->field( 'lottery_scratch_animation_style', __( '刮刮乐样式', 'sakura-imgopt' ), 'select', array(
						'group'   => 'scratch',
						'options' => $this->choices( array(
							'manual'          => __( '手动刮开', 'sakura-imgopt' ),
							'manual_fade'     => __( '手动刮开 + 淡出', 'sakura-imgopt' ),
							'auto_horizontal' => __( '自动横向刮开', 'sakura-imgopt' ),
							'auto_center'     => __( '自动从中心刮开', 'sakura-imgopt' ),
							'none'            => __( '无动画', 'sakura-imgopt' ),
						) ),
						'width'   => 'fit',
					) ),
					$this->field( 'lottery_scratch_animation_duration', __( '刮刮乐时长', 'sakura-imgopt' ), 'number', array( 'group' => 'scratch', 'min' => 100, 'max' => 3000, 'step' => 20, 'unit' => 'ms' ) ),
					$this->field( 'lottery_scratch_auto_reveal_time', __( '自动揭晓时间', 'sakura-imgopt' ), 'number', array( 'group' => 'scratch', 'min' => 0, 'max' => 60000, 'step' => 500, 'unit' => 'ms', 'hint' => __( '倒计时显示在「直接揭晓」按钮上；0 表示不自动揭晓。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_scratch_reveal_percent', __( '刮开比例', 'sakura-imgopt' ), 'number', array( 'group' => 'scratch', 'min' => 10, 'max' => 90, 'step' => 1, 'unit' => '%', 'hint' => __( '按奖品文字区域的刮开面积计算，达到这个比例后立即揭晓。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_scratch_direct_reveal', __( '直接揭晓按钮', 'sakura-imgopt' ), 'toggle', array( 'group' => 'scratch' ) ),
					$this->field( 'lottery_dice_jump_style', __( '骰子跳动样式', 'sakura-imgopt' ), 'select', array(
						'group'   => 'dice',
						'options' => $this->choices( array(
							'light'  => __( '轻跳', 'sakura-imgopt' ),
							'bounce' => __( '弹跳', 'sakura-imgopt' ),
							'fast'   => __( '快速', 'sakura-imgopt' ),
							'none'   => __( '无动画', 'sakura-imgopt' ),
						) ),
						'width'   => 'fit',
					) ),
					$this->field( 'lottery_dice_roll_duration', __( '骰子滚动时长', 'sakura-imgopt' ), 'number', array( 'group' => 'dice', 'min' => 300, 'max' => 3000, 'step' => 50, 'unit' => 'ms' ) ),
					$this->field( 'lottery_dice_step_duration', __( '单步时长', 'sakura-imgopt' ), 'number', array( 'group' => 'dice', 'min' => 80, 'max' => 800, 'step' => 10, 'unit' => 'ms' ) ),
					$this->field( 'lottery_dice_min_step_duration', __( '最小单步时长', 'sakura-imgopt' ), 'number', array( 'group' => 'dice', 'min' => 80, 'max' => 800, 'step' => 10, 'unit' => 'ms', 'hint' => __( '不能大于单步时长。', 'sakura-imgopt' ) ) ),
					$this->field( 'lottery_dice_max_move_duration', __( '最大移动时长', 'sakura-imgopt' ), 'number', array( 'group' => 'dice', 'min' => 1000, 'max' => 8000, 'step' => 100, 'unit' => 'ms' ) ),
					$this->field( 'lottery_dice_compress_after', __( '压缩阈值', 'sakura-imgopt' ), 'number', array( 'group' => 'dice', 'min' => 8, 'max' => 100, 'step' => 1, 'unit' => __( '步', 'sakura-imgopt' ), 'hint' => __( '超过这个步数后动画加速。', 'sakura-imgopt' ) ) ),
				),
				$this->subset( $all, 'animation' ),
				array(
					'save_card' => 'animation',
					// 03 §10.2.2：20 个短字段（开关/下拉/时长），四列最能压缩卡片高度；
					// 每个分组各自成网格，末行不满时留空。
					'cols'      => 4,
					'groups'    => array(
						array( 'key' => 'general', 'title' => __( '通用', 'sakura-imgopt' ), 'open' => true ),
						array( 'key' => 'wheel', 'title' => __( '轮盘', 'sakura-imgopt' ) ),
						array( 'key' => 'scratch', 'title' => __( '刮刮乐', 'sakura-imgopt' ) ),
						array( 'key' => 'dice', 'title' => __( '骰子', 'sakura-imgopt' ) ),
					),
				)
			),
		);

		// Placement travels with the card: Card() turns it into the --g-card-*
		// custom properties the grid reads. Without it every card falls back to the
		// span-6 default and Layout::PAGES is never consulted — which is how this
		// page ended up auto-flowing two-up rows the layout table never asked for.
		foreach ( $cards as $index => $card ) {
			$placement = Layout::card( self::PAGE, (string) $card['id'] );

			if ( null === $placement ) {
				continue;
			}

			$cards[ $index ]['placement'] = $placement;
			$cards[ $index ]['wide']      = 12 === (int) $placement[2];
		}

		$rest             = Payload_Contract::rest_for( rest_url( 'sakura-tools/v1/zibll/lottery' ), 'lottery-rules' );
		$rest['settings'] = esc_url_raw( rest_url( 'sakura-tools/v1/zibll/lottery/settings' ) );
		$rest['health']   = esc_url_raw( rest_url( 'sakura-tools/v1/zibll/lottery/health' ) );

		return array(
			'version' => defined( 'SAKURA_TOOLS_VERSION' ) ? (string) SAKURA_TOOLS_VERSION : '0',
			'page'    => $page,
			'head'    => Page::head_data( $page ),
			'chrome'  => Shell::header_data( 'lottery', 'rules' ),
			'cards'   => $cards,
			/* 时间窗弹窗的文案与中奖记录 / 审计日志共用一份，见 Datetime_Strings。 */
			'strings' => array(
				'empty'        => __( '暂无数据', 'sakura-imgopt' ),
				/* 卡片保存条只有这一句话：所有设置卡统一「保存设置」，位置在卡片右下角。 */
				'save'         => __( '保存设置', 'sakura-imgopt' ),
				'saving'       => __( '保存中…', 'sakura-imgopt' ),
				/* 弹窗标题；正文用服务端 notice 的「已保存。」，两行不重复。 */
				'saved'        => __( '保存成功', 'sakura-imgopt' ),
				'failed'       => __( '保存失败，请重试。', 'sakura-imgopt' ),
				'ok' => __( '通过', 'sakura-imgopt' ),
								'warn' => __( '待处理', 'sakura-imgopt' ),
								'bad' => __( '未通过', 'sakura-imgopt' ),
								'neutral' => __( '提示', 'sakura-imgopt' ),
								'networkFailed' => __( '网络请求失败，服务器没有响应。', 'sakura-imgopt' ),
								/* translators: %d: HTTP status code. */
								'serverFailed' => __( '服务器返回 %d，请稍后重试。', 'sakura-imgopt' ),
					'dirty'        => __( '有改动', 'sakura-imgopt' ),
					'budgetZero'   => __( '预算为 0：当天不会发放这类奖品。', 'sakura-imgopt' ),
					'budgetTitle'  => __( '预算提醒', 'sakura-imgopt' ),
					'hintFallback' => __( '保存后服务端会按范围重新钳制数值，界面会回写落库值。', 'sakura-imgopt' ),
					'confirmTitle' => __( '保存设置', 'sakura-imgopt' ),
					'confirmBody'  => __( '保存会立即发布新的概率快照，前台下一次抽奖就按新配置执行。', 'sakura-imgopt' ),
					'closeLabel'   => __( '关闭', 'sakura-imgopt' ),
					'closeIcon'    => Modal::close_icon(),
					'button'       => __( '知道了', 'sakura-imgopt' ),
				) + Datetime_Strings::window(),
			'rest'    => $rest,
		);
	}

	/**
	 * One form card.
	 *
	 * @param string                            $id     Card id.
	 * @param string                            $kicker Kicker.
	 * @param string                            $title  Title.
	 * @param string                            $desc   Description.
	 * @param array<int,array<string,mixed>>    $fields Fields.
	 * @param array<string,mixed>               $values Values.
	 * @param array<string,mixed>               $extra  Extra card keys.
	 * @return array<string,mixed>
	 */
	private function form_card( string $id, string $kicker, string $title, string $desc, array $fields, array $values, array $extra = array() ): array {
		return array_merge(
			array(
				'id'          => $id,
				'kicker'      => $kicker,
				'title'       => $title,
				'description' => $desc,
				'fields'      => $fields,
				'values'      => $values,
			),
			$extra
		);
	}

	/**
	 * Field descriptor consumed by the shared Field component.
	 *
	 * @param string              $key   Setting key.
	 * @param string              $label Label.
	 * @param string              $type  toggle|number|text|select|textarea.
	 * @param array<string,mixed> $extra Extra keys.
	 * @return array<string,mixed>
	 */
	private function field( string $key, string $label, string $type = 'text', array $extra = array() ): array {
		// 03 §10.2.4：控件中段宽度按 max 的位数推导，clamp() 读它；下限与列宽上限
		// 仍由样式表决定，payload 不写像素。
		if ( isset( $extra['max'] ) && is_numeric( $extra['max'] ) && ! isset( $extra['ch'] ) ) {
			$digits = strlen( (string) (int) $extra['max'] );

			if ( $digits > 0 ) {
				$extra['ch'] = $digits;
			}
		}

		return array_merge(
			array(
				'key'   => $key,
				'id'    => 'sakura_lottery_' . $key,
				'name'  => $key,
				'label' => $label,
				'type'  => $type,
			),
			$extra
		);
	}

	/**
	 * 一处玩法的「单次消耗」字段。
	 *
	 * 单位随 成本类型 变化（积分 / 元），成本类型为「免费」时单位为空、控件禁用；
	 * 三者是同一段契约，复制三份必然会漏改，所以只在 03 §10.2.5 定义一次。
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 * @return array<string,mixed>
	 */
	private function cost_field( string $key, string $label ): array {
		return $this->field(
			$key,
			$label,
			'number',
			array(
				'min'      => 0,
				'max'      => 100000000,
				'step'     => 0.01,
				'hint'     => __( '按「成本类型」换算，扣的是同一种货币。', 'sakura-imgopt' ),
				'unitFrom' => 'lottery_cost_type',
				'units'    => array(
					'points'  => __( '积分', 'sakura-imgopt' ),
					'balance' => __( '元', 'sakura-imgopt' ),
					'none'    => '',
				),
			)
		);
	}

	/**
	 * Turn an assoc map into select options.
	 *
	 * @param array<string,string> $map value => label.
	 * @return array<int,array{value:string,label:string}>
	 */
	private function choices( array $map ): array {
		$out = array();
		foreach ( $map as $value => $label ) {
			$out[] = array( 'value' => (string) $value, 'label' => (string) $label );
		}

		return $out;
	}

	/**
	 * Values owned by one card.
	 *
	 * @param array<string,mixed> $all  All settings.
	 * @param string              $card Card.
	 * @return array<string,mixed>
	 */
	private function subset( array $all, string $card ): array {
		return array_intersect_key( $all, array_flip( Settings::CARDS[ $card ] ) );
	}

	/**
	 * Warnings for the risk card, computed from the saved values.
	 *
	 * @param array<string,mixed> $all All settings.
	 * @return array<int,array{tone:string,text:string}>
	 */
	private function budget_warnings( array $all ): array {
		$out = array();
		if ( 'none' === (string) ( $all['lottery_cost_type'] ?? 'points' ) ) {
			return $out;
		}

		foreach ( array( 'points' => __( '积分', 'sakura-imgopt' ), 'balance' => __( '余额', 'sakura-imgopt' ) ) as $key => $label ) {
			$budget = (float) ( $all[ 'lottery_budget_daily_' . $key ] ?? 0 );
			if ( $budget <= 0 ) {
				$out[] = array(
					'tone' => 'bad',
					'text' => sprintf(
						/* translators: 1: asset name (points/balance), 2: same asset name. */
						__( '每日%1$s预算为 0：当天不会发放%2$s奖，前台会提示「预算已用完」。需要发放就把预算改成大于 0 的值。', 'sakura-imgopt' ),
						$label,
						$label
					),
				);
			}
		}

		return $out;
	}

	/**
	 * "轮盘 / 刮刮乐 / 骰子" plus the off suffix.
	 *
	 * @param array<string,mixed> $all Settings.
	 * @return string
	 */
	private function games_text( array $all ): string {
		$games = array(
			'wheel'   => __( '轮盘', 'sakura-imgopt' ),
			'scratch' => __( '刮刮乐', 'sakura-imgopt' ),
			'dice'    => __( '骰子', 'sakura-imgopt' ),
		);
		$on    = array();
		$off   = array();
		foreach ( $games as $key => $label ) {
			if ( ! empty( $all[ 'lottery_' . $key . '_enabled' ] ) ) {
				$on[] = $label;
			} else {
				$off[] = $label;
			}
		}

		$text = $on ? implode( ' / ', $on ) : __( '全部关闭', 'sakura-imgopt' );

		return $off ? $text . sprintf(
			/* translators: %s: disabled game names. */
			__( '（已关闭：%s）', 'sakura-imgopt' ),
			implode( '、', $off )
		) : $text;
	}

	/**
	 * Whether at least one game is on.
	 *
	 * @param array<string,mixed> $all Settings.
	 * @return bool
	 */
	private function games_on( array $all ): bool {
		foreach ( array( 'wheel', 'scratch', 'dice' ) as $game ) {
			if ( ! empty( $all[ 'lottery_' . $game . '_enabled' ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Human readable activity window.
	 *
	 * @param array<string,mixed> $state State.
	 * @return string
	 */
	private function window_text( array $state ): string {
		$start = (string) ( $state['campaign']['start'] ?? '' );
		$end   = (string) ( $state['campaign']['end'] ?? '' );

		if ( '' === $start && '' === $end ) {
			return __( '不限时间', 'sakura-imgopt' );
		}

		return $start . ' → ' . ( '' === $end ? __( '不限', 'sakura-imgopt' ) : $end );
	}

	/**
	 * Trim trailing zeros from a budget number.
	 *
	 * @param float $value Value.
	 * @return string
	 */
	private function number_text( float $value ): string {
		return rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );
	}
}
