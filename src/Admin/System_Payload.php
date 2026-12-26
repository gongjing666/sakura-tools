<?php
/**
 * Payload for the system settings island.
 *
 * One builder feeds both the inline bootstrap printed by the view and the REST
 * route, so the first paint and a later fetch can never disagree about a value
 * or a translated string. React owns the markup; every sentence stays here,
 * where the translation catalogue already lives.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Admin;

use Sakura\ImageOptimizer\Admin\UI\Modal;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the environment report and the layout options into one array.
 */
final class System_Payload {

	/**
	 * Build the payload.
	 *
	 * @return array<string, mixed>
	 */
	public static function build(): array {
		/*
		 * The shell fetches /pages/system-settings over REST, which never reaches
		 * wp-admin/admin.php and the wp_raise_memory_limit( 'admin' ) it runs.
		 * Mirror that call before collecting the report so SPA navigation and a
		 * full page refresh read the same admin memory limit.
		 */
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		$page    = 'system-settings';
		$report  = Environment_Report::collect();
		$php     = $report['php'];
		$checks  = $report['checks'];
		$summary = $report['summary'];

		$total = count( $checks );
		$score = (int) round(
			( ( (int) $summary['pass'] + (int) $summary['warn'] * 0.5 ) / max( 1, $total ) ) * 100
		);

		$layout = self::layout_section( $page );

		$status_text = (int) $summary['fail'] > 0
			? __( '需要处理', 'sakura-imgopt' )
			: ( (int) $summary['warn'] > 0 ? __( '有建议', 'sakura-imgopt' ) : __( '环境可用', 'sakura-imgopt' ) );

		$payload = array(
			'version' => defined( 'SAKURA_TOOLS_VERSION' ) ? (string) SAKURA_TOOLS_VERSION : '',
			'status'  => array(
				'label' => __( '环境自检', 'sakura-imgopt' ),
				'value' => (string) $summary['pass'] . '/' . (string) $total,
				'unit'  => __( '项通过', 'sakura-imgopt' ),
				'sub'   => sprintf(
					/* translators: 1: environment status, 2: PHP version */
					__( '%1$s · PHP %2$s', 'sakura-imgopt' ),
					$status_text,
					(string) $php['version']
				),
				'tone'  => (int) $summary['fail'] > 0 ? 'bad' : ( (int) $summary['warn'] > 0 ? 'warn' : 'ok' ),
			),
			'score'   => array(
				'label' => __( '环境评分', 'sakura-imgopt' ),
				'value' => $score,
				'unit'  => __( '分', 'sakura-imgopt' ),
				'tone'  => $score >= 80 ? 'ok' : ( $score >= 60 ? 'warn' : 'bad' ),
				'note'  => __( '通过项计满分，建议项计半分', 'sakura-imgopt' ),
				'aria'  => __( '环境评分', 'sakura-imgopt' ),
			),
			'kpis'    => array(
				array(
					'label' => __( '通过', 'sakura-imgopt' ),
					'value' => (string) $summary['pass'],
					'unit'  => __( '项', 'sakura-imgopt' ),
					'sub'   => sprintf(
						/* translators: %d: number of checks. */
						__( '共检测 %d 项', 'sakura-imgopt' ),
						$total
					),
				),
				array(
					'label' => __( '建议', 'sakura-imgopt' ),
					'value' => (string) $summary['warn'],
					'unit'  => __( '项', 'sakura-imgopt' ),
					'sub'   => __( '可优化但不阻断', 'sakura-imgopt' ),
				),
				array(
					'label' => __( '需要处理', 'sakura-imgopt' ),
					'value' => (string) $summary['fail'],
					'unit'  => __( '项', 'sakura-imgopt' ),
					'sub'   => __( '影响核心能力', 'sakura-imgopt' ),
				),
			),
			'cards'   => self::ordered(
				array(
					'environment' => self::environment_card( $page, $report ),
					'layout'      => $layout,
				),
				self::card_ids()
			),
			'rest'    => Payload_Contract::rest_for( rest_url( Rest\System_Controller::NS . '/system/layout' ), 'system-settings' ),
			'strings' => array(
				'close'        => __( '关闭', 'sakura-imgopt' ),
				'dismiss'      => __( '知道了', 'sakura-imgopt' ),
				'saving'       => __( '保存中…', 'sakura-imgopt' ),
				'closeIcon'    => Modal::close_icon(),
				'savedNotice'  => self::saved_notice(),
				'failedNotice' => array(
					'tone'    => 'bad',
					'title'   => __( '设置未保存', 'sakura-imgopt' ),
					'message' => __( '保存失败，请稍后重试。', 'sakura-imgopt' ),
				),
			),
		);

		/*
		 * The island draws the chrome and the page head itself: both renderers
		 * read the same description, so handing the island this data and telling
		 * UI::page() not to print the regions keeps the page at exactly one of
		 * each without the markup belonging to two places.
		 */
		$payload['data'] = array(
			'status' => $payload['status'],
			'score'  => $payload['score'],
			'kpis'   => $payload['kpis'],
		);

		unset( $payload['status'], $payload['score'], $payload['kpis'] );

		$payload['cards'] = array_values( (array) $payload['cards'] );

		$payload['page']   = self::page_args( $payload );
		$payload['head']   = UI\Page::head_data( $payload['page'] );
		$payload['chrome'] = Shell::header_data( 'system', 'settings' );

		return $payload;
	}

	/**
	 * The UI::page() arguments for this island.
	 *
	 * @param array<string,mixed> $payload Payload built so far.
	 * @return array<string,mixed>
	 */
	private static function page_args( array $payload ): array {
		return array(
			'id'      => 'system-settings',
			'module'  => 'system',
			'tab'     => 'settings',
			'eyebrow' => 'SYSTEM READOUT / ' . ( isset( $payload['version'] ) ? (string) $payload['version'] : '' ),
			'title'   => __( '环境概览', 'sakura-imgopt' ),
			'lede'    => __( '服务器运行参数、PHP 扩展与图像引擎能力在这里核对；页面宽度、卡片样式与间隔也在本页统一设置。', 'sakura-imgopt' ),
			'status'  => isset( $payload['data']['status'] ) && is_array( $payload['data']['status'] ) ? $payload['data']['status'] : array(),
			'actions' => array(
				array(
					'label'   => __( '进入图像优化', 'sakura-imgopt' ),
					'url'     => admin_url( 'admin.php?page=sakura-tools-optimize' ),
					'variant' => 'primary',
				),
				array(
					'label'   => __( '重新检测', 'sakura-imgopt' ),
					'url'     => admin_url( 'admin.php?page=sakura-tools' ),
					'variant' => 'ghost',
				),
			),
			'island'  => true,
			/*
			 * Shape of the first paint: the ticket row plus the five cards, in the
			 * order and at the placements the island is about to use. Keeping it here
			 * (rather than in Page) means a new card shows up in the skeleton as soon
			 * as it shows up in the page.
			 */
			'skeleton' => array( 'kpis' => 4, 'kpi' => 130, 'cards' => self::card_ids() ),
		);
	}

	/**
	 * The sentence shown after a successful save.
	 *
	 * Shared by the bootstrap payload and the REST response so the island never
	 * has to guess whether a save succeeded.
	 *
	 * @return array{tone:string,title:string,message:string}
	 */
	public static function saved_notice(): array {
		return array(
			'tone'    => 'ok',
			'title'   => __( '设置已保存', 'sakura-imgopt' ),
			'message' => __( '页面宽度、间隔与卡片样式已应用到所有插件页面。', 'sakura-imgopt' ),
		);
	}

	/**
	 * The cards the island renders, in reading order.
	 *
	 * Kept as one list so LayoutTest can assert it against Layout::PAGES without
	 * rendering anything, and so the payload can never reorder the grid.
	 *
	 * @return array<int, string>
	 */
	public static function card_ids(): array {
		return array( 'environment', 'layout' );
	}

	/**
	 * One read-only card for the whole environment diagnosis.
	 *
	 * Runtime values, image capabilities and extension states each appear once.
	 * The check list is deliberately reduced to actionable rows: a passing row
	 * only repeated a value that its owning group already shows, while the KPI
	 * band above the card still reports the complete pass / warn / fail totals.
	 *
	 * @param string               $page   Page id.
	 * @param array<string, mixed> $report Full environment report.
	 * @return array<string, mixed>
	 */
	private static function environment_card( string $page, array $report ): array {
		$php       = (array) $report['php'];
		$wordpress = (array) $report['wordpress'];
		$engine    = (array) $report['engine'];
		$checks    = (array) $report['checks'];
		$total     = count( $checks );
		$labels    = array(
			'ok'   => __( '通过', 'sakura-imgopt' ),
			'warn' => __( '建议', 'sakura-imgopt' ),
			'fail' => __( '需要处理', 'sakura-imgopt' ),
		);
		$tones     = array(
			'ok'   => 'ok',
			'warn' => 'warn',
			'fail' => 'bad',
		);

		$issues = array_values(
			array_filter(
				$checks,
				static fn( array $check ): bool => 'ok' !== (string) $check['state']
			)
		);

		return array(
			'id'          => 'environment',
			'shape'       => 'composite',
			'kicker'      => 'Environment',
			'title'       => __( '环境诊断', 'sakura-imgopt' ),
			'description' => __( '服务器参数、图像能力与插件依赖合并核对；同一项只显示一次。', 'sakura-imgopt' ),
			'placement'   => self::placement( $page, 'environment' ),
			'groups'      => array(
				'runtime'    => array(
					'id'          => 'runtime',
					'title'       => __( '运行参数', 'sakura-imgopt' ),
					'description' => __( 'PHP、Web 服务与 WordPress 的当前读数。', 'sakura-imgopt' ),
					'columns'     => array( __( '项目', 'sakura-imgopt' ), __( '当前值', 'sakura-imgopt' ) ),
					'rows'        => self::runtime_rows( $php, $wordpress ),
				),
				'image'      => array(
					'id'          => 'image',
					'title'       => __( '图像能力', 'sakura-imgopt' ),
					'description' => self::engine_description( $engine ),
					'columns'     => array( __( '项目', 'sakura-imgopt' ), __( '状态', 'sakura-imgopt' ) ),
					'rows'        => self::engine_rows( $engine ),
				),
				'checks'     => array(
					'id'          => 'checks',
					'title'       => __( '检查结果', 'sakura-imgopt' ),
					'description' => __( '只列需要优化或处理的项目；已通过项不重复显示。', 'sakura-imgopt' ),
					'rows'        => self::issue_rows( $issues, $labels, $tones ),
					'empty'       => sprintf(
						/* translators: %d: total number of checks. */
						__( '全部 %d 项检查均已通过，当前无需处理。', 'sakura-imgopt' ),
						$total
					),
				),
				'extensions' => array(
					'id'          => 'extensions',
					'title'       => __( '其他扩展', 'sakura-imgopt' ),
					'description' => __( '图像扩展已在「图像能力」中显示；S3 上传依赖 cURL 与 OpenSSL。', 'sakura-imgopt' ),
					'items'       => self::extension_items( (array) $report['extensions'] ),
				),
			),
			'notes'       => array(
				__( '检查结果只列异常项；完整通过数见页头环境评分。', 'sakura-imgopt' ),
				__( '扩展按当前 PHP 请求实际加载状态标记；已编译但未在 php.ini 启用的扩展也会显示为未加载。', 'sakura-imgopt' ),
			),
		);
	}

	/**
	 * Sort an id-keyed map into the declared order.
	 *
	 * @param array<string, mixed> $cards Card definitions keyed by id.
	 * @param array<int, string>   $ids   Ids in reading order.
	 * @return array<string, mixed>
	 */
	private static function ordered( array $cards, array $ids ): array {
		$ordered = array();

		foreach ( $ids as $id ) {
			if ( isset( $cards[ $id ] ) ) {
				$ordered[ $id ] = $cards[ $id ];
			}
		}

		return $ordered;
	}

	/**
	 * The writable layout card plus the values behind it.
	 *
	 * @param string $page Page id.
	 * @return array<string, mixed>
	 */
	private static function layout_section( string $page ): array {
		$gaps       = Layout::gaps();
		$appearance = Appearance::get();
		$max_gap    = Layout::MAX_GAP;

		return array(
			'id'          => 'layout',
			'kicker'      => 'Layout & style',
			'title'       => __( '布局设置', 'sakura-imgopt' ),
			'description' => __( '所有插件页面共用页面宽度与卡片样式；背景由插件统一控制，保存后立即生效。', 'sakura-imgopt' ),
			'placement'   => self::placement( $page, 'layout' ),
			'note'        => __( '页面宽度、背景和卡片样式在所有插件页面生效；间隔只影响桌面多列网格，不会清理缓存。', 'sakura-imgopt' ),
			'save'        => __( '保存布局设置', 'sakura-imgopt' ),
			'fields'      => array(
				array(
					'group' => __( '卡片间隔', 'sakura-imgopt' ),
					'type'  => 'number',
					'id'    => 'sakura-gap-x',
					'key'   => 'gapX',
					'label' => __( '左右间隔', 'sakura-imgopt' ),
					'hint'  => sprintf(
						/* translators: %d: maximum gap in pixels. */
						__( '列与列之间 · 0–%d', 'sakura-imgopt' ),
						$max_gap
					),
					'width'     => 'fit',
					'unit'      => 'px',
					'value'     => $gaps['gapX'],
					'min'       => 0,
					'max'       => $max_gap,
					'step'      => 1,
					'inputmode' => 'numeric',
				),
				array(
					'type'  => 'number',
					'id'    => 'sakura-gap-y',
					'key'   => 'gapY',
					'label' => __( '上下间隔', 'sakura-imgopt' ),
					'hint'  => sprintf(
						/* translators: %d: maximum gap in pixels. */
						__( '行与行之间 · 0–%d', 'sakura-imgopt' ),
						$max_gap
					),
					'width'     => 'fit',
					'unit'      => 'px',
					'value'     => $gaps['gapY'],
					'min'       => 0,
					'max'       => $max_gap,
					'step'      => 1,
					'inputmode' => 'numeric',
				),
				array(
					'group' => __( '页面与卡片样式', 'sakura-imgopt' ),
					'type'  => 'number',
					'id'    => 'sakura-page-width',
					'key'   => 'page_width',
					'label' => __( '页面宽度', 'sakura-imgopt' ),
					'hint'  => sprintf(
						/* translators: 1: minimum width, 2: maximum width, 3: default width. */
						__( '内容区最大宽度 · %1$d–%2$d（默认 %3$d）；窗口比它窄时按窗口显示，所以调大后要在更宽的屏幕上才看得出来。', 'sakura-imgopt' ),
						Appearance::MIN_WIDTH,
						Appearance::MAX_WIDTH,
						(int) Appearance::DEFAULTS['page_width']
					),
					'width'     => 'fit',
					'unit'      => 'px',
					'value'     => $appearance['page_width'],
					'min'       => Appearance::MIN_WIDTH,
					'max'       => Appearance::MAX_WIDTH,
					'step'      => 10,
					'inputmode' => 'numeric',
				),
				array(
					'type'  => 'number',
					'id'    => 'sakura-card-border',
					'key'   => 'border_width',
					'label' => __( '边框粗细', 'sakura-imgopt' ),
					'hint'  => sprintf(
						/* translators: %d: maximum border width in pixels. */
						__( '0–%d，0 表示无边框。', 'sakura-imgopt' ),
						Appearance::MAX_BORDER
					),
					'width'     => 'fit',
					'unit'      => 'px',
					'value'     => $appearance['border_width'],
					'min'       => 0,
					'max'       => Appearance::MAX_BORDER,
					'step'      => 1,
					'inputmode' => 'numeric',
				),
				array(
					'type'  => 'number',
					'id'    => 'sakura-card-radius',
					'key'   => 'radius',
					'label' => __( '圆角大小', 'sakura-imgopt' ),
					'hint'  => sprintf(
						/* translators: %d: maximum card radius in pixels. */
						__( '0–%d。', 'sakura-imgopt' ),
						Appearance::MAX_RADIUS
					),
					'width'     => 'fit',
					'unit'      => 'px',
					'value'     => $appearance['radius'],
					'min'       => 0,
					'max'       => Appearance::MAX_RADIUS,
					'step'      => 1,
					'inputmode' => 'numeric',
				),
				array(
					'type'    => 'select',
					'id'      => 'sakura-card-shadow',
					'key'     => 'shadow',
					'label'   => __( '边框阴影', 'sakura-imgopt' ),
					'hint'    => __( '只表达层级，不改变卡片边框。', 'sakura-imgopt' ),
					'width'   => 'fit',
					'value'   => $appearance['shadow'],
					'options' => array(
						array( 'value' => 'default', 'label' => __( '默认', 'sakura-imgopt' ) ),
						array( 'value' => 'none', 'label' => __( '无', 'sakura-imgopt' ) ),
						array( 'value' => 'soft', 'label' => __( '轻', 'sakura-imgopt' ) ),
						array( 'value' => 'strong', 'label' => __( '强', 'sakura-imgopt' ) ),
					),
				),
			),
		);
	}

	/**
	 * Server-resolved placement, so a card never moves after hydration.
	 *
	 * @param string $page Page id.
	 * @param string $card Card id.
	 * @return array<int, int>|null Row, column, span.
	 */
	private static function placement( string $page, string $card ): ?array {
		return Layout::card( Layout::layout_for_page( $page ), $card );
	}

	/**
	 * Runtime rows.
	 *
	 * @param array<string, mixed> $php       PHP report.
	 * @param array<string, mixed> $wordpress WordPress report.
	 * @return array<int, array<string, mixed>>
	 */
	private static function runtime_rows( array $php, array $wordpress ): array {
		$rows = array(
			array(
				'label' => __( 'PHP 版本', 'sakura-imgopt' ),
				'value' => (string) $php['version'],
				'muted' => '',
			),
			array(
				'label' => __( '运行方式', 'sakura-imgopt' ),
				'value' => (string) $php['sapi_label'],
				'muted' => (string) $php['sapi'],
			),
			array(
				'label' => __( 'Web 服务器', 'sakura-imgopt' ),
				'value' => '' !== (string) $php['server_software'] ? (string) $php['server_software'] : __( '未知', 'sakura-imgopt' ),
				'muted' => '',
			),
			array(
				'label' => __( '内存上限', 'sakura-imgopt' ),
				'value' => self::limit( (string) $php['memory_limit'] ),
				'muted' => '',
			),
			array(
				'label' => __( '最大执行时间', 'sakura-imgopt' ),
				'value' => self::seconds( (string) $php['max_execution_time'] ),
				'muted' => '',
			),
			array(
				'label' => __( '上传文件上限', 'sakura-imgopt' ),
				'value' => self::limit( (string) $php['upload_limit'] ),
				'muted' => '',
			),
			array(
				'label' => __( 'POST 上限', 'sakura-imgopt' ),
				'value' => self::limit( (string) $php['post_limit'] ),
				'muted' => '',
			),
			array(
				'label' => __( 'OPcache', 'sakura-imgopt' ),
				'value' => (string) $php['opcache']['label'],
				'muted' => '',
			),
			array(
				'label' => __( 'WordPress', 'sakura-imgopt' ),
				'value' => (string) $wordpress['version'],
				'muted' => (string) $wordpress['environment'],
			),
			array(
				'label' => __( '数据库', 'sakura-imgopt' ),
				'value' => '' !== (string) $wordpress['db_version'] ? (string) $wordpress['db_version'] : __( '未知', 'sakura-imgopt' ),
				'muted' => __( 'MySQL / MariaDB', 'sakura-imgopt' ),
			),
			array(
				'label' => __( '时区', 'sakura-imgopt' ),
				'value' => '' !== (string) $wordpress['timezone'] ? (string) $wordpress['timezone'] : __( '未知', 'sakura-imgopt' ),
				'muted' => '',
			),
		);

		return $rows;
	}

	/**
	 * Engine rows.
	 *
	 * @param array<string, mixed> $engine Engine report.
	 * @return array<int, array<string, mixed>>
	 */
	private static function engine_rows( array $engine ): array {
		$formats = array();
		foreach ( (array) $engine['formats'] as $format => $supported ) {
			$formats[] = array( (string) $format, $supported ? 'ok' : 'warn' );
		}

		return array(
			array(
				'label'  => 'Imagick',
				'value'  => '' !== (string) $engine['imagick'] ? (string) $engine['imagick'] : __( '未安装', 'sakura-imgopt' ),
				'muted'  => '',
				'badges' => array(
					array(
						'' !== (string) $engine['imagick'] ? __( '可用', 'sakura-imgopt' ) : __( '不可用', 'sakura-imgopt' ),
						'' !== (string) $engine['imagick'] ? 'ok' : 'warn',
					),
				),
			),
			array(
				'label'  => 'GD',
				'value'  => '' !== (string) $engine['gd'] ? (string) $engine['gd'] : __( '未安装', 'sakura-imgopt' ),
				'muted'  => '',
				'badges' => array(
					array(
						'' !== (string) $engine['gd'] ? __( '可用', 'sakura-imgopt' ) : __( '不可用', 'sakura-imgopt' ),
						'' !== (string) $engine['gd'] ? 'ok' : 'warn',
					),
				),
			),
			array(
				'label'  => __( '支持格式', 'sakura-imgopt' ),
				'value'  => '',
				'muted'  => '',
				'badges' => $formats,
			),
		);
	}

	/**
	 * Describe which editor WordPress will use without repeating it as a row.
	 *
	 * @param array<string, mixed> $engine Engine report.
	 * @return string
	 */
	private static function engine_description( array $engine ): string {
		if ( '' !== (string) $engine['imagick'] ) {
			return __( '当前首选 Imagick，GD 作为回退；格式按 WordPress 图像编辑器的实际能力标记。', 'sakura-imgopt' );
		}

		if ( '' !== (string) $engine['gd'] ) {
			return __( '当前使用 GD；格式按 WordPress 图像编辑器的实际能力标记。', 'sakura-imgopt' );
		}

		return __( '未检测到可用的图像编辑器；图片处理能力当前不可用。', 'sakura-imgopt' );
	}

	/**
	 * Actionable check rows only.
	 *
	 * @param array<int, array<string, mixed>> $checks    Non-passing checks.
	 * @param array<string, string>            $labels    State labels.
	 * @param array<string, string>            $tones     State tones.
	 * @return array<int, array<string, mixed>>
	 */
	private static function issue_rows( array $checks, array $labels, array $tones ): array {
		$rows = array();

		foreach ( $checks as $check ) {
			$state = (string) $check['state'];

			$rows[] = array(
				'label'      => (string) $check['label'],
				'stateLabel' => $labels[ $state ] ?? $state,
				'tone'       => $tones[ $state ] ?? 'warn',
				'note'       => (string) $check['note'],
			);
		}

		return $rows;
	}

	/**
	 * Extension badges that are not already covered by the image group.
	 *
	 * @param array<int, array<string, mixed>> $extensions Extension report.
	 * @return array<int, array{name:string,loaded:bool}>
	 */
	private static function extension_items( array $extensions ): array {
		$items = array();

		foreach ( $extensions as $extension ) {
			$name = (string) $extension['name'];

			if ( in_array( $name, array( 'Imagick', 'GD' ), true ) ) {
				continue;
			}

			$items[] = array(
				'name'   => $name,
				'loaded' => (bool) $extension['loaded'],
			);
		}

		return $items;
	}

	/**
	 * Format a byte-limit string the way the old view did.
	 *
	 * @param string $value Raw ini value.
	 * @return string
	 */
	private static function limit( string $value ): string {
		if ( '' === $value ) {
			return __( '未知', 'sakura-imgopt' );
		}

		if ( '-1' === $value ) {
			return __( '不限制', 'sakura-imgopt' );
		}

		return $value;
	}

	/**
	 * Format a seconds value.
	 *
	 * @param string $value Raw ini value.
	 * @return string
	 */
	private static function seconds( string $value ): string {
		if ( '' === $value ) {
			return __( '未知', 'sakura-imgopt' );
		}

		if ( '0' === $value ) {
			return __( '不限制', 'sakura-imgopt' );
		}

		return sprintf( /* translators: %s: seconds. */ __( '%s 秒', 'sakura-imgopt' ), $value );
	}
}
