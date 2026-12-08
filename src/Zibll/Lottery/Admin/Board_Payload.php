<?php
/**
 * Payload for lottery-board.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Admin;

use Sakura\ImageOptimizer\Admin\Payload_Contract;
use Sakura\ImageOptimizer\Admin\Shell;
use Sakura\ImageOptimizer\Admin\Layout;
use Sakura\ImageOptimizer\Admin\UI\Modal;
use Sakura\ImageOptimizer\Admin\UI\Page;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Board_Service;

/**
 * The dice board editor: visual canvas, inspector, save and simulation.
 */
final class Board_Payload {

	/**
	 * Build the island payload.
	 *
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$board = $this->board_data();
		$tiles = is_array( $board['tiles'] ?? null ) ? $board['tiles'] : array();
		$rules = is_array( $board['board']['rules'] ?? null ) ? $board['board']['rules'] : array();
		$placement = Layout::card( 'lottery-board', 'board' );

		$page = array(
			'id'       => 'lottery-board',
			'module'   => 'lottery',
			'tab'      => 'board',
			'eyebrow'  => __( '子比抽奖中心 / 骰子棋盘', 'sakura-imgopt' ),
			'title'    => __( '骰子棋盘', 'sakura-imgopt' ),
			'lede'     => __( '在画布上选中格子，右侧编辑名称、效果、外观与动效；保存后前台棋盘立即使用这套配置。', 'sakura-imgopt' ),
			'island'   => true,
			'skeleton' => array( 'cards' => array( 'board' ) ),
			'status'   => array(
				'label' => __( '棋盘', 'sakura-imgopt' ),
				'value' => count( $tiles ) > 0 ? sprintf( '%d', count( $tiles ) ) : __( '未配置', 'sakura-imgopt' ),
				'unit'  => count( $tiles ) > 0 ? __( '格', 'sakura-imgopt' ) : '',
				'tone'  => count( $tiles ) >= 2 ? 'ok' : 'warn',
				'sub'   => $this->sub_text( $board, $rules ),
			),
		);

		$cards = array(
			array(
				'id'          => 'board',
				'kicker'      => 'Board',
				'title'       => __( '骰子棋盘编辑器', 'sakura-imgopt' ),
				'description' => __( '左侧调整结构，中间点击格子，右侧编辑属性。第 0 格固定为起点，末格为终点；保存会重算棋盘哈希，仿真不会写库。', 'sakura-imgopt' ),
				'placement'   => $placement,
				'wide'        => is_array( $placement ) && 12 === (int) $placement[2],
				'board'       => $board,
			),
		);

		$rest            = Payload_Contract::rest_for( rest_url( 'sakura-tools/v1/zibll/lottery' ), 'lottery-board' );
		$rest['board']   = esc_url_raw( rest_url( 'sakura-tools/v1/zibll/lottery/board' ) );
		$rest['simulate'] = esc_url_raw( rest_url( 'sakura-tools/v1/zibll/lottery/board/simulate' ) );

		return array(
			'version' => defined( 'SAKURA_TOOLS_VERSION' ) ? (string) SAKURA_TOOLS_VERSION : '0',
			'page'    => $page,
			'head'    => Page::head_data( $page ),
			'chrome'  => Shell::header_data( 'lottery', 'board' ),
			'cards'   => $cards,
			'strings' => $this->strings(),
			'rest'    => $rest,
		);
	}

	/**
	 * Copy for the editor.
	 *
	 * Every visible label, hint, error and aria-label travels here; the React
	 * component never carries a second Chinese dictionary (14 §7).
	 *
	 * @return array<string,string>
	 */
	private function strings(): array {
		return array(
			'kicker'            => __( '棋盘编辑器', 'sakura-imgopt' ),
			'save'              => __( '保存棋盘', 'sakura-imgopt' ),
			'saving'            => __( '保存中…', 'sakura-imgopt' ),
			'saved'            => __( '棋盘已保存。', 'sakura-imgopt' ),
			'saveFailed'        => __( '保存失败，请重试。', 'sakura-imgopt' ),
			'networkFailed'     => __( '网络请求失败，服务器没有响应。', 'sakura-imgopt' ),
			/* translators: %d: HTTP status code. */
			'serverFailed'      => __( '服务器返回 %d，请稍后重试。', 'sakura-imgopt' ),
			'dirty'             => __( '有未保存的改动', 'sakura-imgopt' ),
			'clean'             => __( '已保存', 'sakura-imgopt' ),
			'discard'           => __( '还原改动', 'sakura-imgopt' ),
			'discardConfirm'    => __( '放弃所有未保存的棋盘改动，回到上次保存的版本？', 'sakura-imgopt' ),
			'leaveConfirm'      => __( '有未保存的棋盘改动，确定离开？', 'sakura-imgopt' ),
			'undo'              => __( '撤销', 'sakura-imgopt' ),
			'redo'              => __( '重做', 'sakura-imgopt' ),
			'tileCount'         => __( '总格数', 'sakura-imgopt' ),
			'tileCountHint'     => __( '2–48 格；改大补格，改小删格。', 'sakura-imgopt' ),
			'maxLaps'           => __( '最多轮回次数', 'sakura-imgopt' ),
			'maxLapsHint'       => __( '0 表示不限。', 'sakura-imgopt' ),
			'hash'              => __( '棋盘哈希', 'sakura-imgopt' ),
			'hashEmpty'         => __( '尚未保存', 'sakura-imgopt' ),
			'unlimited'         => __( '不限', 'sakura-imgopt' ),
			'structureTitle'    => __( '棋盘结构', 'sakura-imgopt' ),
			'structureHint'     => __( '第 0 格起点，末格终点。', 'sakura-imgopt' ),
			'addTile'           => __( '末尾加一格', 'sakura-imgopt' ),
			'insertTile'        => __( '在后面插入', 'sakura-imgopt' ),
			'duplicateTile'     => __( '复制选中格', 'sakura-imgopt' ),
			'deleteTile'        => __( '删除选中格', 'sakura-imgopt' ),
			'copySuffix'        => __( '副本', 'sakura-imgopt' ),
			'starter'           => __( '使用推荐模板', 'sakura-imgopt' ),
			'starterHint'       => __( '生成 12 格起步棋盘。', 'sakura-imgopt' ),
			'legend'            => __( '图例', 'sakura-imgopt' ),
			'legendStart'       => __( '起点', 'sakura-imgopt' ),
			'legendReward'      => __( '奖励', 'sakura-imgopt' ),
			'legendAction'      => __( '移动', 'sakura-imgopt' ),
			'legendEmpty'       => __( '空格', 'sakura-imgopt' ),
			'canvasTitle'       => __( '棋盘画布', 'sakura-imgopt' ),
			'canvasHint'        => __( '单击格子选中；方向键移动，Home / End 跳到首尾。', 'sakura-imgopt' ),
			/* translators: %d: number of tiles. */
			'canvasCount'       => __( '%d 个格子', 'sakura-imgopt' ),
			'canvasArrangementZ' => __( 'Z 字型', 'sakura-imgopt' ),
			'canvasArrangementS' => __( 'S 字型', 'sakura-imgopt' ),
			'canvasArrangementSpiral' => __( '螺旋型', 'sakura-imgopt' ),
			'emptyBoardTitle'   => __( '还没有棋盘', 'sakura-imgopt' ),
			'emptyBoardHint'    => __( '从推荐模板开始，或在左侧手动添加两格以上再保存。', 'sakura-imgopt' ),
			/* translators: %d: tile index. */
			'tileFallbackName'  => __( '第 %d 格', 'sakura-imgopt' ),
			/* translators: %d: tile index. */
			'tileIndexLabel'    => __( '第 %d 格', 'sakura-imgopt' ),
			/* translators: 1: tile index, 2: tile name, 3: effect summary. */
			'tileAria'          => __( '第 %1$d 格，%2$s，%3$s', 'sakura-imgopt' ),
			/* translators: 1: tile index, 2: tile name. */
			'tileOption'        => __( '%1$d. %2$s', 'sakura-imgopt' ),
			'inspectorTitle'    => __( '格子检查器', 'sakura-imgopt' ),
			'inspectorEmpty'    => __( '先在画布中选择一个格子。', 'sakura-imgopt' ),
			'selectedTile'      => __( '当前选中', 'sakura-imgopt' ),
			'tabTile'           => __( '格子', 'sakura-imgopt' ),
			'tabAppearance'     => __( '外观', 'sakura-imgopt' ),
			'tabMotion'         => __( '动效', 'sakura-imgopt' ),
			'tileName'          => __( '格子名称', 'sakura-imgopt' ),
			'tileNameHint'      => __( '最多 60 个字符；留空时画布显示「第 N 格」。', 'sakura-imgopt' ),
			'tileEffect'        => __( '效果类型', 'sakura-imgopt' ),
			'tileEffectHint'    => __( '效果决定走到这里时发生什么。', 'sakura-imgopt' ),
			'tileParam'         => __( '效果参数', 'sakura-imgopt' ),
			'noParam'           => __( '此效果无需额外参数。', 'sakura-imgopt' ),
			'previewLabel'      => __( '预览', 'sakura-imgopt' ),
			'tileRoleStart'     => __( '起点固定在第 0 格，效果不可更改。', 'sakura-imgopt' ),
			'tileRoleFinish'    => __( '末格是终点：到达后本轮结束；奖励仍会结算。', 'sakura-imgopt' ),
			'tileRoleNormal'    => __( '中间格可以选择任意效果。', 'sakura-imgopt' ),
			'startName'         => __( '起点', 'sakura-imgopt' ),
			'finishName'        => __( '终点', 'sakura-imgopt' ),
			'prevTile'          => __( '上一格', 'sakura-imgopt' ),
			'nextTile'          => __( '下一格', 'sakura-imgopt' ),
			'moveEarlier'       => __( '前移一格', 'sakura-imgopt' ),
			'moveLater'         => __( '后移一格', 'sakura-imgopt' ),
			'appearanceTitle'   => __( '外观', 'sakura-imgopt' ),
			'appearanceHint'    => __( '这些选项会随棋盘保存，并直接应用到前台骰子棋盘。', 'sakura-imgopt' ),
			'arrangement'       => __( '排列方式', 'sakura-imgopt' ),
			'arrangementZ'      => __( 'Z 字型（逐行）', 'sakura-imgopt' ),
			'arrangementS'      => __( 'S 字型（往返）', 'sakura-imgopt' ),
			'arrangementSpiral' => __( '螺旋型（向心）', 'sakura-imgopt' ),
			'arrangementHintZ'  => __( '每行从左到右。', 'sakura-imgopt' ),
			'arrangementHintS'  => __( '相邻行方向交替，路径连续。', 'sakura-imgopt' ),
			'arrangementHintSpiral' => __( '从左上角开始，顺时针向棋盘中心盘旋。', 'sakura-imgopt' ),
			'theme'             => __( '画布主题', 'sakura-imgopt' ),
			'themeNeutral'      => __( '中性灰', 'sakura-imgopt' ),
			'themeWarm'         => __( '暖纸色', 'sakura-imgopt' ),
			'themeInk'          => __( '深色墨台', 'sakura-imgopt' ),
			'accent'            => __( '强调色', 'sakura-imgopt' ),
			'accentHint'        => __( '用于选中格、起点与玩家棋子的高亮。', 'sakura-imgopt' ),
			'accentCustom'      => __( '自定义强调色', 'sakura-imgopt' ),
			'radius'            => __( '格子圆角', 'sakura-imgopt' ),
			'radiusSquare'      => __( '直角', 'sakura-imgopt' ),
			'radiusMedium'      => __( '轻圆角', 'sakura-imgopt' ),
			'radiusRound'       => __( '大圆角', 'sakura-imgopt' ),
			'appearanceNote'    => __( '预览与前台棋盘使用同一套主题、圆角与排列语义。', 'sakura-imgopt' ),
			'motionTitle'       => __( '动效', 'sakura-imgopt' ),
			'motionHint'        => __( '前台棋盘切换当前格时使用这套过渡；系统开启「减少动态效果」时会自动关闭。', 'sakura-imgopt' ),
			'motionStyle'       => __( '交互动效', 'sakura-imgopt' ),
			'motionNone'        => __( '关闭', 'sakura-imgopt' ),
			'motionSubtle'      => __( '克制', 'sakura-imgopt' ),
			'motionPlayful'     => __( '活泼', 'sakura-imgopt' ),
			'motionDuration'    => __( '时长', 'sakura-imgopt' ),
			'motionDurationHint' => __( '100–1200 毫秒。', 'sakura-imgopt' ),
			'milliseconds'      => __( '毫秒', 'sakura-imgopt' ),
			'motionNote'        => __( '画布中的悬停与选中反馈会即时使用这个时长。', 'sakura-imgopt' ),
			'validationTitle'   => __( '保存检查', 'sakura-imgopt' ),
			/* translators: %d: number of problems. */
			'validationErrors'  => __( '还有 %d 项需要处理。', 'sakura-imgopt' ),
			'validationWarnings' => __( '另有提示，不会阻止保存。', 'sakura-imgopt' ),
			'validationLocate'  => __( '定位', 'sakura-imgopt' ),
			'checkRuleStartEnd' => __( '第 0 格固定为起点，末格固定为终点', 'sakura-imgopt' ),
			'checkRuleMiddle'   => __( '中间格不能设置为起点', 'sakura-imgopt' ),
			'checkRuleTeleport' => __( '传送目标需位于棋盘范围内', 'sakura-imgopt' ),
			'checkRuleAuto'     => __( '保存前自动检查格子完整性', 'sakura-imgopt' ),
			'errorTooFew'       => __( '棋盘至少需要 2 个格子。', 'sakura-imgopt' ),
			'errorTooMany'      => __( '棋盘最多 48 个格子。', 'sakura-imgopt' ),
			'errorStartFirst'   => __( '第 0 格必须是起点。', 'sakura-imgopt' ),
			'errorStartOther'   => __( '只有第 0 格可以是起点。', 'sakura-imgopt' ),
			/* translators: %d: tile index. */
			'errorRewardPoints' => __( '第 %d 格：积分奖励必须是 1–100,000,000 的整数。', 'sakura-imgopt' ),
			/* translators: %d: tile index. */
			'errorRewardBalance' => __( '第 %d 格：余额奖励必须大于 0，最多两位小数。', 'sakura-imgopt' ),
			/* translators: %d: tile index. */
			'errorMoveZero'     => __( '第 %d 格：移动步数不能为 0。', 'sakura-imgopt' ),
			/* translators: 1: tile index, 2: highest valid target index. */
			'errorTeleportRange' => __( '第 %1$d 格：传送目标必须在 0–%2$d 之间。', 'sakura-imgopt' ),
			/* translators: %d: tile index. */
			'errorNameLong'     => __( '第 %d 格：名称最多 60 个字符。', 'sakura-imgopt' ),
			'errorMaxLaps'      => __( '最多轮回次数必须是 0–100,000 的整数。', 'sakura-imgopt' ),
			/* translators: %d: tile index. */
			'errorUnknownEffect' => __( '第 %d 格：未知的效果类型。', 'sakura-imgopt' ),
			/* translators: %d: number of problems. */
			'errorSaveBlocked'  => __( '请先处理 %d 项问题再保存。', 'sakura-imgopt' ),
			/* translators: %d: tile index. */
			'warningTeleportSelf' => __( '第 %d 格：传送目标指向自己，会原地停留。', 'sakura-imgopt' ),
			/* translators: %d: tile index. */
			'warningMoveWrap'   => __( '第 %d 格：移动步数超过棋盘长度，会绕圈。', 'sakura-imgopt' ),
			'simulate'          => __( '仿真 20 万次', 'sakura-imgopt' ),
			'simulating'        => __( '仿真中…', 'sakura-imgopt' ),
			'simulateFailed'    => __( '仿真失败，请先修正棋盘。', 'sakura-imgopt' ),
			'simulateHint'      => __( '仿真只预演落点与返还率，不会写数据库。', 'sakura-imgopt' ),
			'simTitle'          => __( '落点分布', 'sakura-imgopt' ),
			'simStale'          => __( '棋盘已改动，下面是上一次仿真的结果。', 'sakura-imgopt' ),
			'simRolls'          => __( '投掷次数', 'sakura-imgopt' ),
			'simReturn'         => __( '返还率', 'sakura-imgopt' ),
			'simExpected'        => __( '期望产出', 'sakura-imgopt' ),
			'simCost'           => __( '单次成本', 'sakura-imgopt' ),
			'simHits'           => __( '落点次数', 'sakura-imgopt' ),
			'simRate'           => __( '命中率', 'sakura-imgopt' ),
			'simClose'          => __( '清除结果', 'sakura-imgopt' ),
			'simEmpty'          => __( '还没有仿真结果。', 'sakura-imgopt' ),
			'closeLabel'        => __( '关闭', 'sakura-imgopt' ),
			'closeIcon'         => Modal::close_icon(),
			'mascot'            => Modal::mascot(),
			'button'            => __( '知道了', 'sakura-imgopt' ),
		);
	}

	/**
	 * Live board read model, or an empty shape without a real database.
	 *
	 * @return array<string,mixed>
	 */
	private function board_data(): array {
		global $wpdb;

		if ( $wpdb instanceof \wpdb ) {
			$data = Context::create( $wpdb )->board_service()->data();
			if ( is_array( $data ) ) {
				return $data;
			}
		}

		return array(
			'campaign' => 0,
			'board'    => null,
			'tiles'    => array(),
			'effects'  => Board_Service::effects(),
			'defaults' => Board_Service::default_rules(),
		);
	}

	/**
	 * Second line of the head status card.
	 *
	 * @param array<string,mixed> $board Board data.
	 * @param array<string,mixed> $rules Rules.
	 * @return string
	 */
	private function sub_text( array $board, array $rules ): string {
		$board_row = is_array( $board['board'] ?? null ) ? $board['board'] : array();
		if ( ! $board_row ) {
			return __( '尚未创建棋盘', 'sakura-imgopt' );
		}

		$laps = isset( $rules['max_laps'] ) ? (int) $rules['max_laps'] : 0;
		$hash = (string) ( $board_row['snapshot_hash'] ?? '' );

		return sprintf(
			/* translators: 1: max laps, 2: short hash. */
			__( '最大圈数 %1$s · 哈希 %2$s', 'sakura-imgopt' ),
			0 === $laps ? __( '不限', 'sakura-imgopt' ) : (string) $laps,
			'' !== $hash ? substr( $hash, 0, 10 ) : '—'
		);
	}
}
