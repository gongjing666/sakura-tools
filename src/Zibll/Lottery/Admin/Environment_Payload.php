<?php
/**
 * Payload for lottery-environment.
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

/**
 * Dependency checks, versions and the whitelisted repair actions.
 */
final class Environment_Payload {

	/**
	 * Build the island payload.
	 *
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$service = Environment_Service::from_context();
		if ( $service ) {
			$checks   = $service->checks();
			$versions = $service->versions();
			$summary  = $service->summary( $checks );
		} else {
			$checks   = array();
			$versions = array();
			$summary  = array( 'tone' => 'neutral', 'text' => __( '无法检测', 'sakura-imgopt' ), 'ok' => 0, 'warn' => 0, 'bad' => 0, 'total' => 0 );
		}

		$page = self::page_meta();
		$page['status'] = self::status( $summary );

		$cards = array(
			array(
				'id'          => 'env-checks',
				'kicker'      => 'Diagnostics',
				'title'       => __( '依赖检查', 'sakura-imgopt' ),
				'description' => __( '每一行是一个依赖；未通过的项会写明后果和能修的动作。', 'sakura-imgopt' ),
				'rows'        => $checks,
				'summary'     => $summary,
				'compact'     => true,
			),
			array(
				'id'          => 'env-versions',
				'kicker'      => 'Versions',
				'title'       => __( '版本与标识', 'sakura-imgopt' ),
				'description' => __( '排障时需要对照的固定值。', 'sakura-imgopt' ),
				'rows'        => $versions,
				'compact'     => true,
				'split'       => true,
			),
			array(
				'id'          => 'env-repair',
				'kicker'      => 'Repair',
				'title'       => __( '修复动作', 'sakura-imgopt' ),
				'description' => __( '只做加法：建表、补设置、排队列、刷重写规则。不会删表，也不会覆盖已保存的设置。', 'sakura-imgopt' ),
				'actions'     => array(
					array(
						'key'     => 'all',
						'label'   => __( '一键修复', 'sakura-imgopt' ),
						'hint'    => __( '建表 + 补设置 + 建活动 + 排队列 + 建抽奖页 + 刷重写规则', 'sakura-imgopt' ),
						'variant' => 'primary',
					),
					array(
						'key'   => 'tables',
						'label' => __( '重建数据表', 'sakura-imgopt' ),
						'hint'  => __( '按表结构版本补齐 16 张表', 'sakura-imgopt' ),
					),
					array(
						'key'   => 'option',
						'label' => __( '补齐设置', 'sakura-imgopt' ),
						'hint'  => __( '只补缺失键，保留已保存的值', 'sakura-imgopt' ),
					),
					array(
						'key'   => 'cron',
						'label' => __( '重排发奖队列', 'sakura-imgopt' ),
						'hint'  => __( '每小时处理一次待发奖品', 'sakura-imgopt' ),
					),
					array(
						'key'   => 'rewrite',
						'label' => __( '刷新前台入口', 'sakura-imgopt' ),
						'hint'  => __( '按当前入口（独立页或 /lucky 路由）重写规则', 'sakura-imgopt' ),
					),
					array(
						'key'   => 'page',
						'label' => __( '创建抽奖页面', 'sakura-imgopt' ),
						'hint'  => __( '新建「幸运游乐场」独立页并套用抽奖模板；已在用的页面会被接管，不覆盖标题与内容', 'sakura-imgopt' ),
					),
				),
				'notes'       => array(
					__( '检测到旧插件抽奖表时，所有修复都会被拒绝：先按切换手册完成 16 表改名。', 'sakura-imgopt' ),
					__( '修复动作会写入审计日志，可以在「审计日志」里查到。', 'sakura-imgopt' ),
					__( '独立页可进导航菜单、有自己的标题与固定链接；页面里也可以改用短代码 [sakura_lottery] 嵌入。', 'sakura-imgopt' ),
				),
			),
		);

		/*
		 * 依赖检查 7 列跨两行、版本与修复各 5 列堆在右列；这些位置全在
		 * Layout::PAGES，payload 不转发的话三张卡会退回 span 6 自动流。
		 */
		foreach ( $cards as $index => $card ) {
			$placement = Layout::card( 'lottery-environment', (string) $card['id'] );

			if ( null === $placement ) {
				continue;
			}

			$cards[ $index ]['placement'] = $placement;
			$cards[ $index ]['wide']      = 12 === (int) $placement[2];
		}

		$rest         = Payload_Contract::rest_for( rest_url( 'sakura-tools/v1/zibll/lottery' ), 'lottery-environment' );
		$rest['health'] = esc_url_raw( rest_url( 'sakura-tools/v1/zibll/lottery/health' ) );
		$rest['repair'] = esc_url_raw( rest_url( 'sakura-tools/v1/zibll/lottery/repair' ) );

		return array(
			'version' => defined( 'SAKURA_TOOLS_VERSION' ) ? (string) SAKURA_TOOLS_VERSION : '0',
			'page'    => $page,
			'head'    => Page::head_data( $page ),
			'chrome'  => Shell::header_data( 'lottery', 'environment' ),
			'cards'   => $cards,
			'strings' => array(
				'empty'        => __( '暂无检测项', 'sakura-imgopt' ),
				'recheck'      => __( '重新检测', 'sakura-imgopt' ),
				'checking'     => __( '检测中…', 'sakura-imgopt' ),
				'running'      => __( '修复中…', 'sakura-imgopt' ),
				'repaired'     => __( '修复动作已执行，下面是重新检测的结果。', 'sakura-imgopt' ),
				'failed'       => __( '操作失败，请稍后重试。', 'sakura-imgopt' ),
				'confirmTitle' => __( '执行修复动作？', 'sakura-imgopt' ),
				'confirmBody'  => __( '修复只做加法：建表、补设置、排发奖队列、建抽奖页、刷新重写规则；不会删表或覆盖已保存的值。', 'sakura-imgopt' ),
				'confirm'      => __( '执行', 'sakura-imgopt' ),
				'cancel'       => __( '取消', 'sakura-imgopt' ),
				'ok'           => __( '通过', 'sakura-imgopt' ),
				'warn'         => __( '待处理', 'sakura-imgopt' ),
				'bad'          => __( '未通过', 'sakura-imgopt' ),
				'neutral'      => __( '提示', 'sakura-imgopt' ),
				'networkFailed' => __( '网络请求失败，服务器没有响应。', 'sakura-imgopt' ),
				/* translators: %d: HTTP status code. */
				'serverFailed' => __( '服务器返回 %d，请稍后重试。', 'sakura-imgopt' ),
				'fix'          => __( '修复', 'sakura-imgopt' ),
				'fixLabel'     => __( '可用修复', 'sakura-imgopt' ),
				'closeLabel'   => __( '关闭', 'sakura-imgopt' ),
				'closeIcon'    => Modal::close_icon(),
				'mascot'       => Modal::mascot(),
				'button'       => __( '知道了', 'sakura-imgopt' ),
			),
			'rest'    => $rest,
		);
	}

	/**
	 * Page head for the repair response, so the status card follows the re-check.
	 *
	 * @param array<string,mixed> $summary Summary.
	 * @return array<string,mixed>
	 */
	public static function head_for( array $summary ): array {
		$page           = self::page_meta();
		$page['status'] = self::status( $summary );

		return Page::head_data( $page );
	}

	/**
	 * Page identity shared by build() and head_for().
	 *
	 * @return array<string,mixed>
	 */
	private static function page_meta(): array {
		return array(
			'id'       => 'lottery-environment',
			'module'   => 'lottery',
			'tab'      => 'environment',
			'eyebrow'  => __( '子比抽奖中心 / 环境自检', 'sakura-imgopt' ),
			'title'    => __( '环境自检', 'sakura-imgopt' ),
			'lede'     => __( '先确认依赖是否就绪：16 张数据表与存储引擎、抽奖设置、活动与快照、发奖队列、前台入口、子比资产函数、主题卡密表与 Redis 限流。缺项可以在本页直接修复。', 'sakura-imgopt' ),
			'island'   => true,
			'skeleton' => array( 'cards' => array( 'env-checks', 'env-versions', 'env-repair' ) ),
		);
	}

	/**
	 * Head status derived from the summary.
	 *
	 * @param array<string,mixed> $summary Summary.
	 * @return array<string,mixed>
	 */
	private static function status( array $summary ): array {
		return array(
			'label' => __( '自检结论', 'sakura-imgopt' ),
			'value' => (string) ( $summary['text'] ?? '' ),
			'tone'  => (string) ( $summary['tone'] ?? 'neutral' ),
			'sub'   => sprintf(
				/* translators: 1: total checks, 2: warnings, 3: failures. */
				__( '%1$d 项检查 · %2$d 项待处理 · %3$d 项未通过', 'sakura-imgopt' ),
				(int) ( $summary['total'] ?? 0 ),
				(int) ( $summary['warn'] ?? 0 ),
				(int) ( $summary['bad'] ?? 0 )
			),
			'badge' => array(
				'text' => 'ok' === ( $summary['tone'] ?? '' ) ? __( '通过', 'sakura-imgopt' ) : ( 'bad' === ( $summary['tone'] ?? '' ) ? __( '未通过', 'sakura-imgopt' ) : __( '部分通过', 'sakura-imgopt' ) ),
				'tone' => 'warn' === ( $summary['tone'] ?? '' ) ? 'warn' : ( 'bad' === ( $summary['tone'] ?? '' ) ? 'bad' : ( 'ok' === ( $summary['tone'] ?? '' ) ? 'ok' : 'neutral' ) ),
			),
		);
	}
}
