<?php
/**
 * Payload for lottery-pools.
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

/**
 * One shared prize pool: every item carries the games it may be drawn for.
 */
final class Pools_Payload {

	/**
	 * Layout id that owns this page's card placement.
	 */
	private const PAGE = 'lottery-pools';

	/**
	 * Build the island payload.
	 *
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$page = array(
			'id'       => 'lottery-pools',
			'module'   => 'lottery',
			'tab'      => 'pools',
			'eyebrow'  => __( '子比抽奖中心 / 独立奖池', 'sakura-imgopt' ),
			'title'    => __( '独立奖池', 'sakura-imgopt' ),
			'lede'     => __( '轮盘与刮刮乐共用一个奖池：每条奖品用「归属」决定它出现在哪个玩法里；卡密/优惠券绑定子比主题的库存批次，按未使用数量实时发卡。改完保存会发布新的概率快照。骰子用棋盘，不在这里配置。', 'sakura-imgopt' ),
			'island'   => true,
			'skeleton' => array( 'cards' => array( 'pool-shared' ) ),
		);

		$cards = array(
			array(
				'id'          => 'pool-shared',
				'kicker'      => 'Pool',
				'title'       => __( '共用奖池', 'sakura-imgopt' ),
				'description' => __( '轮盘与刮刮乐共用这一份条目，「归属」决定它出现在哪个玩法。某个玩法只要在共用奖池里有了自己的条目，就只按共用奖池发奖，旧的两套奖池不再参与；保存后才写库并发布新的概率快照。卡密/优惠券不设插件库存，绑定一个主题库存批次；一个批次只能给一个奖品，不能拆给轮盘和刮刮乐两个奖品，保存与中奖时都会按主题未使用数量再次校验。', 'sakura-imgopt' ),
				'pool'        => $this->pool_data(),
			),
		);

		// The grid reads placement from custom properties; without this copy every card
		// falls back to the span-6 default and Layout::PAGES is never consulted.
		foreach ( $cards as $index => $card ) {
			$placement = Layout::card( self::PAGE, (string) $card['id'] );

			if ( null === $placement ) {
				continue;
			}

			$cards[ $index ]['placement'] = $placement;
			$cards[ $index ]['wide']      = 12 === (int) $placement[2];
		}

		// 14 §3: extra endpoints are named keys holding a sub-array of absolute URLs;
		// the island never concatenates a path itself.
		$rest          = Payload_Contract::rest_for( rest_url( 'sakura-tools/v1/zibll/lottery' ), 'lottery-pools' );
		$pool_base     = rest_url( 'sakura-tools/v1/zibll/lottery/pools/shared' );
		$rest['media'] = \Sakura\ImageOptimizer\Admin\UI\Media_Picker::rest();
		$rest['pools'] = array(
			'url'         => esc_url_raw( $pool_base ),
			'draft'       => esc_url_raw( $pool_base . '/draft' ),
			'toggle'      => esc_url_raw( $pool_base . '/toggle' ),
			'toggleBatch' => esc_url_raw( $pool_base . '/toggle-batch' ),
		);

		return array(
			'version' => defined( 'SAKURA_TOOLS_VERSION' ) ? (string) SAKURA_TOOLS_VERSION : '0',
			'page'    => $page,
			'head'    => Page::head_data( $page ),
			'chrome'  => Shell::header_data( 'lottery', 'pools' ),
			'cards'   => $cards,
			'strings' => $this->strings() + \Sakura\ImageOptimizer\Admin\UI\Media_Picker::strings(),
			'rest'    => $rest,
			'data'    => array(
				'mediaLook'   => \Sakura\ImageOptimizer\Admin\UI\Media_Picker::look(),
				'mediaPolicy' => \Sakura\ImageOptimizer\Admin\UI\Media_Picker::policy(),
				'mediaStrings' => \Sakura\ImageOptimizer\Admin\UI\Media_Picker::strings(),
				'mediaExpand'  => \Sakura\ImageOptimizer\Admin\UI\Media_Picker::expand(),
				'mediaIcons'   => \Sakura\ImageOptimizer\Admin\UI\Media_Picker::icons(),
			),
		);
	}

	/**
	 * Copy used by the island.
	 *
	 * @return array<string,string>
	 */
	private function strings(): array {
		return array(
			'empty'        => __( '这个奖池还没有条目，用上面的表单添加一条。', 'sakura-imgopt' ),
			'lastItemHint' => __( '奖池至少要保留一条可发奖的奖品才能保存：要换新奖品，先添加新的，再删除旧的。', 'sakura-imgopt' ),
			'save'         => __( '保存奖池', 'sakura-imgopt' ),
			'saving'       => __( '保存中…', 'sakura-imgopt' ),
			'saved'        => __( '奖池已保存，已发布新的概率快照。', 'sakura-imgopt' ),
			'failed'       => __( '保存失败，请重试。', 'sakura-imgopt' ),
			'networkFailed' => __( '网络请求失败，服务器没有响应。', 'sakura-imgopt' ),
			/* translators: %d: HTTP status code. */
			'serverFailed' => __( '服务器返回 %d，请稍后重试。', 'sakura-imgopt' ),
			'conflict'     => __( '奖池已被他人修改，已重新载入最新数据。请确认后再保存。', 'sakura-imgopt' ),
			'nameRequired' => __( '请先填写奖品名称。', 'sakura-imgopt' ),
			'formAdd'      => __( '添加到奖池', 'sakura-imgopt' ),
			'formEdit'     => __( '编辑奖池项', 'sakura-imgopt' ),
			'formHint'     => __( '当前操作不会请求服务器', 'sakura-imgopt' ),
			'apply'        => __( '添加到草稿', 'sakura-imgopt' ),
			'updateDraft'  => __( '更新到草稿', 'sakura-imgopt' ),
			'cancelEdit'   => __( '取消编辑', 'sakura-imgopt' ),
			'applyHint'    => __( '此处只修改浏览器草稿，不会访问数据库。', 'sakura-imgopt' ),
			'name'         => __( '奖品名称', 'sakura-imgopt' ),
			'image'        => __( '奖品图片', 'sakura-imgopt' ),
			'imagePlaceholder' => __( '粘贴图片 URL', 'sakura-imgopt' ),
			'imageHint'    => __( '建议使用正方形图片。', 'sakura-imgopt' ),
			'imageRemove'  => __( '移除', 'sakura-imgopt' ),
			'imageChoose'  => __( '选择媒体库', 'sakura-imgopt' ),
			'imageUnavailable' => __( '媒体库加载失败，请检查网络后重试。', 'sakura-imgopt' ),
			'type'         => __( '奖品类型', 'sakura-imgopt' ),
			'value'        => __( '奖品数值', 'sakura-imgopt' ),
			'valueHint'    => __( '仅积分奖励与余额奖励使用。', 'sakura-imgopt' ),
			'cardStock'    => __( '主题库存批次', 'sakura-imgopt' ),
			'cardStockEmpty' => __( '请选择主题后台已创建的批次', 'sakura-imgopt' ),
			'cardStockHint' => __( '绑定子比主题后台已创建的卡密/优惠码批次；一个批次只能给一个奖品（该奖品可用「归属」同时出现在两个玩法），插件只按未使用数量实时发卡。', 'sakura-imgopt' ),
			'cardStockLive' => __( '主题可用 {available} 张 / 共 {total} 张，保存与中奖时都会再次校验。', 'sakura-imgopt' ),
			'cardStockExhausted' => __( '该批次当前没有可用卡密（共 {total} 张）。', 'sakura-imgopt' ),
			'cardStockRequired' => __( '请先选择主题库存批次。', 'sakura-imgopt' ),
			'cardStockTaken' => __( '已被「{name}」占用', 'sakura-imgopt' ),
			'cardStockTakenHint' => __( '该批次已被「{name}」占用；同一个批次不能拆给两个奖品（轮盘与刮刮乐也不行）。', 'sakura-imgopt' ),
			'cardStockRefresh' => __( '刷新库存', 'sakura-imgopt' ),
			'cardStockRefreshing' => __( '刷新中…', 'sakura-imgopt' ),
			'cardStockRefreshFailed' => __( '库存刷新失败，请重试。', 'sakura-imgopt' ),
			'cardStockMissing' => __( '已失效', 'sakura-imgopt' ),
			'cardStockOption' => __( '{type} / {key} / 可用 {available} 张', 'sakura-imgopt' ),
			'audience'     => __( '归属', 'sakura-imgopt' ),
			'audienceHint' => __( '决定这条奖品出现在哪个玩法的奖池里。', 'sakura-imgopt' ),
			'audienceBoth' => __( '通用（轮盘 + 刮刮乐）', 'sakura-imgopt' ),
			'audienceWheel' => __( '仅轮盘', 'sakura-imgopt' ),
			'audienceScratch' => __( '仅刮刮乐', 'sakura-imgopt' ),
			'stockTotal'   => __( '投放数量', 'sakura-imgopt' ),
			'stockHint'    => __( '只用于实物奖励与虚拟奖品；-1 表示不限量。', 'sakura-imgopt' ),
			'stockHintIssued' => __( '已发放 {issued} 份；修改投放数量会保留已发放数，剩余自动重算。', 'sakura-imgopt' ),
			'stockBelowIssued' => __( '已发放 {issued} 份，投放数量不能小于已发放数量。', 'sakura-imgopt' ),
			'weight'       => __( '中奖权重', 'sakura-imgopt' ),
			'weightHint'   => __( '只在同归属的奖池内参与计算。', 'sakura-imgopt' ),
			'limit'        => __( '单用户该奖池项上限', 'sakura-imgopt' ),
			'limitHint'    => __( '0 表示不设置数量上限；填 1 表示每人最多中一次。', 'sakura-imgopt' ),
			'sort'         => __( '排序', 'sakura-imgopt' ),
			'enableItem'   => __( '启用奖池项', 'sakura-imgopt' ),
			'instructions' => __( '虚拟奖品说明', 'sakura-imgopt' ),
			'instructionsHint' => __( '只对虚拟奖品生效；随奖品保存，人工发放时可参考。', 'sakura-imgopt' ),
			'detailTitle'  => __( '奖池明细', 'sakura-imgopt' ),
			'detailHint'   => __( '基础概率按归属分别计算：轮盘 = 权重 ÷ 轮盘有效总权重；刮刮乐同理。', 'sakura-imgopt' ),
			'summaryItems' => __( '奖池项', 'sakura-imgopt' ),
			'summaryWeightWheel' => __( '轮盘总权重', 'sakura-imgopt' ),
			'summaryWeightScratch' => __( '刮刮乐总权重', 'sakura-imgopt' ),
			'summaryStock' => __( '有效库存', 'sakura-imgopt' ),
			'auditOpen'    => __( '检查重复绑定', 'sakura-imgopt' ),
			'auditTitle'   => __( '重复绑定检查', 'sakura-imgopt' ),
			'auditClean'   => __( '没有发现重复绑定。', 'sakura-imgopt' ),
			'auditFound'   => __( '发现 {count} 个批次被多个奖品占用；请解除其中一边的绑定后再保存。', 'sakura-imgopt' ),
			'auditRow'     => __( '{batch}：{owners}', 'sakura-imgopt' ),
			'auditOwner'   => __( '#{id} {name}（{game}）', 'sakura-imgopt' ),
			'auditGameShared' => __( '共用奖池', 'sakura-imgopt' ),
			'auditGameWheel' => __( '轮盘池', 'sakura-imgopt' ),
			'auditGameScratch' => __( '刮刮乐池', 'sakura-imgopt' ),
			'auditCount'   => __( '发现 {count} 个重复批次', 'sakura-imgopt' ),
			'auditRecheck' => __( '重新检查', 'sakura-imgopt' ),
			'auditChecking' => __( '检查中…', 'sakura-imgopt' ),
			'auditFailed'  => __( '检查失败，请重试。', 'sakura-imgopt' ),
			'colId'        => __( 'ID', 'sakura-imgopt' ),
			'colName'      => __( '名称', 'sakura-imgopt' ),
			'colType'      => __( '类型', 'sakura-imgopt' ),
			'colAmount'    => __( '奖品金额', 'sakura-imgopt' ),
			'colStock'     => __( '库存状态', 'sakura-imgopt' ),
			'colWeight'    => __( '权重 / 概率', 'sakura-imgopt' ),
			'probWheel'    => __( '轮盘 {value}', 'sakura-imgopt' ),
			'probScratch'  => __( '刮刮乐 {value}', 'sakura-imgopt' ),
			'colAudience'  => __( '归属', 'sakura-imgopt' ),
			'colStatus'    => __( '状态', 'sakura-imgopt' ),
			'colActions'   => __( '操作', 'sakura-imgopt' ),
			'selectAll'    => __( '全选', 'sakura-imgopt' ),
			'selectColumn' => __( '选择', 'sakura-imgopt' ),
			'selectRow'    => __( '选择「{name}」', 'sakura-imgopt' ),
			'selectedCount' => __( '已选 {count} 项', 'sakura-imgopt' ),
			'bulkToolbar'  => __( '奖池明细批量操作', 'sakura-imgopt' ),
			'bulkEnable'   => __( '批量启用', 'sakura-imgopt' ),
			'bulkDisable'  => __( '批量停用', 'sakura-imgopt' ),
			'bulkDelete'   => __( '批量删除', 'sakura-imgopt' ),
			'bulkClear'    => __( '清除选择', 'sakura-imgopt' ),
			'bulkDeleteTitle' => __( '从草稿中移除 {count} 项？', 'sakura-imgopt' ),
			'bulkDeleteMessage' => __( '这些条目只是从浏览器草稿里移除；保存奖池后才会从数据库删除并发布新的概率快照。', 'sakura-imgopt' ),
			'bulkDeleteConfirm' => __( '移除', 'sakura-imgopt' ),
			'bulkToggleFailed' => __( '批量启停失败，请重试。', 'sakura-imgopt' ),
			'bulkBusy'     => __( '处理中…', 'sakura-imgopt' ),
			'bulkNeedsClean' => __( '有未保存的改动；先保存或撤销这些改动，再批量启停。', 'sakura-imgopt' ),
			'cancel'       => __( '取消', 'sakura-imgopt' ),
			'edit'         => __( '编辑', 'sakura-imgopt' ),
			'remove'       => __( '删除', 'sakura-imgopt' ),
			'enable'       => __( '启用', 'sakura-imgopt' ),
			'disable'      => __( '停用', 'sakura-imgopt' ),
			'toggleFailed' => __( '启停失败，请重试。', 'sakura-imgopt' ),
			'stock'        => __( '库存', 'sakura-imgopt' ),
			'stockTheme'   => __( '主题', 'sakura-imgopt' ),
			'stockThemeLive' => __( '主题可用 {available} 张', 'sakura-imgopt' ),
			'stockLegacyCap' => __( '插件上限 {plugin} 张', 'sakura-imgopt' ),
			'stockNoBatch' => __( '未绑定库存批次', 'sakura-imgopt' ),
			'stockIssued'  => __( '已发放 {issued} 份', 'sakura-imgopt' ),
			'unlimited'    => __( '无限', 'sakura-imgopt' ),
			'dirty'        => __( '有未保存的改动', 'sakura-imgopt' ),
			'clean'        => __( '没有改动', 'sakura-imgopt' ),
			'campaignMissing' => __( '还没有创建抽奖活动，请先在「环境自检」执行一键修复。', 'sakura-imgopt' ),
			'typePoints'   => __( '积分奖励', 'sakura-imgopt' ),
			'typeBalance'  => __( '余额奖励', 'sakura-imgopt' ),
			'typeCard'     => __( '卡密/优惠券', 'sakura-imgopt' ),
			'typePhysical' => __( '实物奖励', 'sakura-imgopt' ),
			'typeVirtual'  => __( '虚拟奖品', 'sakura-imgopt' ),
			'typeNone'     => __( '谢谢参与', 'sakura-imgopt' ),
			'cardTypeCoupon' => __( '优惠码', 'sakura-imgopt' ),
			'cardTypeVipCoupon' => __( 'VIP 优惠码', 'sakura-imgopt' ),
			'cardTypeCustom' => __( '自定义卡密', 'sakura-imgopt' ),
			'cardTypeBalance' => __( '余额充值卡', 'sakura-imgopt' ),
			'cardTypePoints' => __( '积分兑换卡', 'sakura-imgopt' ),
			'cardTypeVip'  => __( 'VIP 兑换卡', 'sakura-imgopt' ),
			'closeLabel'   => __( '关闭', 'sakura-imgopt' ),
			'closeIcon'    => Modal::close_icon(),
			'mascot'       => Modal::mascot(),
			'button'       => __( '知道了', 'sakura-imgopt' ),
		);
	}

	/**
	 * Live shared pool read model, or an empty shape without a real database.
	 *
	 * @return array<string,mixed>
	 */
	private function pool_data(): array {
		global $wpdb;

		if ( $wpdb instanceof \wpdb ) {
			$data = Context::create( $wpdb )->pool_service()->data( 'shared' );
			if ( ! is_wp_error( $data ) ) {
				return $data;
			}
		}

		return array(
			'game'     => 'shared',
			'campaign' => 0,
			'items'    => array(),
			'stocks'   => array(),
			'bindings' => array(),
			'baseline' => '',
			'summary'  => array( 'item_count' => 0, 'total_weight' => 0, 'effective_stock' => 0 ),
		);
	}
}
