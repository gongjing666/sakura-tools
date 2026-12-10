<?php
/**
 * Static card placement for the admin screens.
 *
 * Cards sit in a 12-column CSS grid with explicit rows. Each page declares the
 * reading order, and for every card the row, the column it starts in and how
 * many columns it spans. The server writes those onto the card as plain CSS, so
 * the browser paints the final arrangement on its first frame — no drag engine,
 * no absolute positioning, no script.
 *
 * Rows are explicit because the views render cards in code order, which is not
 * the order they are read in; CSS Grid alone would pack by DOM order and leave
 * gaps wherever the two disagree.
 *
 * This replaced the draggable canvas in 1.27. The arrangement below is the one
 * signed off in the test environment (2026-11-14).
 *
 * @package Sakura_ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Card placement table and the site-wide gap option.
 */
final class Layout {

	/**
	 * Site-wide card gap option.
	 */
	public const GAPS_OPTION = 'sakura_imgopt_layout_gaps';

	/**
	 * Default card gaps in pixels.
	 */
	public const DEFAULT_GAPS = array(
		'gapX' => 20,
		'gapY' => 20,
	);

	/**
	 * Largest gap the settings screen accepts.
	 */
	public const MAX_GAP = 48;

	/**
	 * Card placement, keyed by layout id.
	 *
	 * - order: the sequence cards are read in.
	 * - cards: card id => array( row, column, span ) in the 12-column grid, both
	 *   1-based. Two cards share a row when their columns + spans fit inside 12.
	 *
	 * @var array<string, array{order: array<int, string>, cards: array<string, array{0:int,1:int,2:int}>}>
	 */
	public const PAGES = array(
		's3' => array(
			'order' => array( 'profiles', 'connection', 'behaviour', 'resilience', 'upload-metrics', 'monitoring' ),
			'cards' => array(
				'profiles' => array( 1, 1, 12 ),
				// Connection owns a full row: it is still the tallest card, and a
				// half-width column forced its fields into one long strip.
				'connection' => array( 2, 1, 12 ),
				'behaviour' => array( 3, 1, 6 ),
				'resilience' => array( 3, 7, 6 ),
				// 监控卡是自定义双面板（显式 shape=composite），整行更可读；它前面的
				// 上传吞吐因此无法配对，也占整行 —— 两张卡按 5/4 行依次排列（2026-12-10）。
				'upload-metrics' => array( 4, 1, 12 ),
				'monitoring' => array( 5, 1, 12 ),
			),
		),
		// Single- and two-card screens. Written out so a card added to the view
		// later lands predictably instead of inheriting a half-width default.
		// 队列控制：上传在上、删除在下。两块各占整行，因为每块都有自己的
		// 工具条和表格；并排会把八列表格压到无法阅读。
		'queue' => array(
			'order' => array( 'upload', 'delete' ),
			'cards' => array(
				'upload' => array( 1, 1, 12 ),
				'delete' => array( 2, 1, 12 ),
			),
		),
		'files-log' => array(
			'order' => array( 'log' ),
			'cards' => array(
				'log' => array( 1, 1, 12 ),
			),
		),
		'files-settings' => array(
			'order' => array( 'appearance', 'settings' ),
			'cards' => array(
				'appearance' => array( 1, 1, 12 ),
				'settings' => array( 2, 1, 12 ),
			),
		),
		'system-settings' => array(
			// 环境概览：四张只读卡两两并排（2×2），布局设置卡整行收尾。
			'order' => array( 'runtime', 'engine', 'checks', 'extensions', 'layout' ),
			'cards' => array(
				'runtime'    => array( 1, 1, 6 ),
				'engine'     => array( 1, 7, 6 ),
				'checks'     => array( 2, 1, 6 ),
				'extensions' => array( 2, 7, 6 ),
				'layout'     => array( 3, 1, 12 ),
			),
		),
		'image' => array(
			// 顺序按上传管线：裁剪策略 → 命名 → 压缩与格式 → 批量（存量库）。
			// rename 与 compress 都含复合控件（规则组合行 / 格式 chip 网格 + 限值行），
			// 半列会把 control 压到 262px；2026-12-09 实测：compress 半列 1243px，
			// 整行 929px —— 并列既没省高度，又把 chip 压成竖排文字。
			'order' => array( 'thumbs', 'rename', 'compress', 'bulk' ),
			'cards' => array(
				'thumbs'   => array( 1, 1, 12 ),
				'rename'   => array( 2, 1, 12 ),
				'compress' => array( 3, 1, 12 ),
				'bulk'     => array( 4, 1, 12 ),
			),
		),
		'thumb' => array(
			'order' => array( 'switches', 'scopes', 'scenes', 'advanced', 'sizes', 'stats', 'rollback', 'cache' ),
			'cards' => array(
				'switches' => array( 1, 1, 6 ),
				'scopes' => array( 1, 7, 6 ),
				'scenes' => array( 2, 1, 6 ),
				'advanced' => array( 2, 7, 6 ),
				'sizes' => array( 3, 1, 12 ),
				'stats' => array( 4, 1, 6 ),
				'rollback' => array( 4, 7, 6 ),
				'cache' => array( 5, 1, 12 ),
			),
		),
		'backup' => array(
			'order' => array( 'usage', 'policy', 'access' ),
			'cards' => array(
				'usage' => array( 1, 1, 8 ),
				'policy' => array( 1, 9, 4 ),
				'access' => array( 2, 1, 8 ),
			),
		),
		'image-stats' => array(
			'order' => array( 'history' ),
			'cards' => array(
				'history' => array( 1, 1, 12 ),
			),
		),
		'sync' => array(
			'order' => array( 'ignored', 'tasks', 'health', 'storage', 'notes', 'reconcile', 'logs' ),
			'cards' => array(
				'ignored' => array( 1, 1, 12 ),
				'tasks' => array( 2, 1, 12 ),
				'health' => array( 3, 1, 6 ),
				'storage' => array( 3, 7, 6 ),
				'notes' => array( 4, 1, 12 ),
				'reconcile' => array( 5, 1, 12 ),
				'logs' => array( 6, 1, 12 ),
			),
		),
		'rewrite' => array(
			'order' => array( 'target', 'scan', 'run', 'history' ),
			'cards' => array(
				'target'  => array( 1, 1, 12 ),
				'scan'    => array( 2, 1, 12 ),
				'run'     => array( 3, 1, 12 ),
				'history' => array( 4, 1, 12 ),
			),
		),
		'cost' => array(
			'order' => array( 'demand', 'table', 'notes' ),
			'cards' => array(
				'demand' => array( 1, 1, 12 ),
				'table'  => array( 2, 1, 12 ),
				'notes'  => array( 3, 1, 12 ),
			),
		),
		'files-queue' => array(
			'order' => array( 'capability-matrix', 'queue', 'execute', 'users' ),
			// One full-width column: permissions first, then request review,
			// execution and user management.
			'cards' => array(
				'capability-matrix' => array( 1, 1, 12 ),
				'queue'             => array( 2, 1, 12 ),
				'execute'           => array( 3, 1, 12 ),
				'users'             => array( 4, 1, 12 ),
			),
		),
		'files-space' => array(
			'order' => array( 'space_diag', 'space_payment', 'space_entry', 'space_editor', 'space_gate', 'space_vip', 'space_level', 'space_plans', 'space_grants', 'space_reconcile' ),
			'cards' => array(
				'space_diag' => array( 1, 1, 12 ),
				'space_payment' => array( 2, 1, 12 ),
				'space_entry' => array( 3, 1, 6 ),
				'space_editor' => array( 3, 7, 6 ),
				'space_gate' => array( 4, 1, 6 ),
				'space_vip' => array( 4, 7, 6 ),
				'space_level' => array( 5, 1, 12 ),
				'space_plans' => array( 6, 1, 12 ),
				'space_grants' => array( 7, 1, 6 ),
				'space_reconcile' => array( 7, 7, 6 ),
			),
		),
		'zibll-performance' => array(
			'order' => array( 'license-cache', 'cache-status' ),
			'cards' => array(
				// Equal columns: the settings and the readout are one review
				// surface, and a 7/5 split made the right table feel secondary.
				'license-cache' => array( 1, 1, 6 ),
				'cache-status'  => array( 1, 7, 6 ),
			),
		),
		'lottery-environment' => array(
			'order' => array( 'env-checks', 'env-versions', 'env-repair' ),
			'cards' => array(
				// Two columns: the checks list owns the left 7 columns and spans
				// both rows; versions and repair stack in the right 5.
				'env-checks'   => array( 1, 1, 7 ),
				'env-versions' => array( 1, 8, 5 ),
				'env-repair'   => array( 2, 8, 5 ),
			),
		),
		'lottery-rules' => array(
			'order' => array( 'rules-status', 'rules-copy', 'rules-campaign', 'rules-risk', 'rules-budget', 'rules-animation' ),
			'cards' => array(
				// 只读状态与公告高度接近，并排第一排；四张设置卡各自独占一整排。
				'rules-status'    => array( 1, 1, 6 ),
				'rules-copy'      => array( 1, 7, 6 ),
				'rules-campaign'  => array( 2, 1, 12 ),
				'rules-risk'      => array( 3, 1, 12 ),
				'rules-budget'    => array( 4, 1, 12 ),
				'rules-animation' => array( 5, 1, 12 ),
			),
		),
		'lottery-pools' => array(
			'order' => array( 'pool-shared' ),
			'cards' => array(
				'pool-shared' => array( 1, 1, 12 ),
			),
		),
		'lottery-board' => array(
			'order' => array( 'board' ),
			'cards' => array(
				'board' => array( 1, 1, 12 ),
			),
		),
		'lottery-fulfillment' => array(
			'order' => array( 'fulfillment' ),
			'cards' => array(
				'fulfillment' => array( 1, 1, 12 ),
			),
		),
		'lottery-records' => array(
			'order' => array( 'records' ),
			'cards' => array(
				'records' => array( 1, 1, 12 ),
			),
		),
		'lottery-audit' => array(
			'order' => array( 'audit' ),
			'cards' => array(
				'audit' => array( 1, 1, 12 ),
			),
		),
		'lottery-economics' => array(
			'order' => array( 'econ-games', 'econ-dice' ),
			'cards' => array(
				'econ-games' => array( 1, 1, 12 ),
				'econ-dice'  => array( 2, 1, 12 ),
			),
		),

	);

	/**
	 * 卡片形态：决定它能占多宽（03 §10.2.0）。
	 *
	 * 只读指标、表格与图表、含复合控件的表单不能压进半列；其余可以。
	 * 只读卡默认按内容判成 table（整行）；短键值 / 徽标清单可显式声明 `readout`
	 * 参与半列配对（环境概览的四张诊断卡就是这么做的）。
	 *
	 * @param array<string,mixed> $card Card descriptor.
	 * @return string composite|table|chart|readout|prose|form
	 */
	public static function shape( array $card ): string {
		/*
		 * 只读内容，不看声明。判定顺序：
		 * 1. 卡片刻意声明的 shape；
		 * 2. 图表；
		 * 3. 表格 / 行列清单（含 rows）；
		 * 4. 字段形态：复合控件 > 纯文本 > 普通表单；
		 * 5. unknown —— 载荷里读不出内容（内容由 REST 后拉的页面就是这样）。
		 *
		 * 注意：不用卡片的 wide 字段。它是历史遗留，部分载荷写的值与实际放置矛盾
		 * （storage-connection 的 upload-metrics 写 wide:true，表里却是 6+6）。
		 */
		if ( isset( $card['shape'] ) && is_string( $card['shape'] ) && '' !== $card['shape'] ) {
			return (string) $card['shape'];
		}

		foreach ( array( 'chart', 'charts', 'chart_groups' ) as $key ) {
			if ( ! empty( $card[ $key ] ) ) {
				return 'chart';
			}
		}

		foreach ( array( 'table', 'table_rows', 'columns', 'rows' ) as $key ) {
			if ( ! empty( $card[ $key ] ) ) {
				return 'table';
			}
		}

		$fields = isset( $card['fields'] ) && is_array( $card['fields'] ) ? $card['fields'] : array();

		if ( array() === $fields ) {
			return 'unknown';
		}

		return self::shape_from_fields( $fields );
	}

	/**
	 * 从字段类型读出形态。
	 *
	 * @param array<int,mixed> $fields Field descriptors.
	 * @return string composite|prose|form
	 */
	private static function shape_from_fields( array $fields ): string {
		/*
		 * 复合控件：本身有最小可读宽的控件。custom 是组合控件的逃生口，同样按复合处理。
		 * checkgrid（复选方框网格）不在此列：它会自动换列，半列照样读得下去。
		 */
		$composite = array( 'formats', 'limits', 'size-table', 'size-grid', 'rule-composer', 'scene', 'custom' );
		$types     = array();

		foreach ( $fields as $field ) {
			if ( is_array( $field ) && isset( $field['type'] ) ) {
				$types[ (string) $field['type'] ] = true;
			}
		}

		foreach ( array_keys( $types ) as $type ) {
			if ( in_array( (string) $type, $composite, true ) ) {
				return 'composite';
			}
		}

		if ( 1 === count( $types ) && isset( $types['textarea'] ) ) {
			return 'prose';
		}

		return 'form';
	}

	/**
	 * 形态是否只能整行。
	 *
	 * @param string $shape Shape.
	 * @return bool
	 */
	public static function wide_only( string $shape ): bool {
		return in_array( $shape, array( 'composite', 'table', 'chart' ), true );
	}

	/**
	 * 一次算出整页每张卡的行、列与跨度。
	 *
	 * 规则（2026-12-09）：只能整行的形态独占一行；其余相邻两张配对成 6+6，
	 * 落单的那张留在左列、右列留空，不拉伸。顺序取自 Layout::PAGES[layout].order，
	 * 手写的 span 不再参与计算。
	 *
	 * @param string                       $layout Layout id.
	 * @param array<int,array<string,mixed>> $cards Cards in reading order.
	 * @return array<string,array{0:int,1:int,2:int}> Card id => [ row, column, span ].
	 */
	public static function plan( string $layout, array $cards ): array {
		// PAGES 里的 order 本来就是列表，直接取用（array_values 会被 PHPStan 判为无操作）。
		$order    = isset( self::PAGES[ $layout ]['order'] ) ? (array) self::PAGES[ $layout ]['order'] : array();
		$declared = isset( self::PAGES[ $layout ]['cards'] ) ? (array) self::PAGES[ $layout ]['cards'] : array();

		if ( array() === $order ) {
			return array();
		}

		$by_id = array();
		foreach ( $cards as $card ) {
			if ( is_array( $card ) && isset( $card['id'] ) ) {
				$by_id[ (string) $card['id'] ] = $card;
			}
		}

		$shape_of = static function ( string $id ) use ( $by_id ): string {
			return self::shape( isset( $by_id[ $id ] ) ? (array) $by_id[ $id ] : array() );
		};

		$span_of = static function ( string $id ) use ( $declared ): int {
			return isset( $declared[ $id ][2] ) ? (int) $declared[ $id ][2] : 0;
		};

		$plan  = array();
		$row   = 0;
		$count = count( $order );

		for ( $index = 0; $index < $count; $index++ ) {
			$id = (string) $order[ $index ];

			/*
			 * 宽度：内容说「必须整行」就整行，设计表说整行也整行。只有两处都不要求
			 * 整行的卡片才可能进半列 —— 这就是「composite/table/chart 永远整行」。
			 */
			if ( self::wide_only( $shape_of( $id ) ) || $span_of( $id ) >= 12 ) {
				$row++;
				$plan[ $id ] = array( $row, 1, 12 );
				continue;
			}

			$next_id = $index + 1 < $count ? (string) $order[ $index + 1 ] : '';

			/*
			 * 配对：只有下一张也能进半列才并排（6+6 填满一行）。落单的那张独占整行 ——
			 * 半列留个洞比整行更难看，也会让读者以为下面还有内容。
			 */
			if ( '' !== $next_id && ! self::wide_only( $shape_of( $next_id ) ) && $span_of( $next_id ) < 12 ) {
				$row++;
				$plan[ $id ]      = array( $row, 1, 6 );
				$plan[ $next_id ] = array( $row, 7, 6 );
				$index++;
				continue;
			}

			$row++;
			$plan[ $id ] = array( $row, 1, 12 );
		}

		return $plan;
	}

	/**
	 * Site-wide gaps, clamped to the supported range.
	 *
	 * @return array{gapX:int,gapY:int}
	 */
	public static function gaps(): array {
		return self::sanitize_gaps( get_option( self::GAPS_OPTION, self::DEFAULT_GAPS ) );
	}

	/**
	 * Sanitize the site-wide gap option.
	 *
	 * @param mixed $value Raw option value.
	 * @return array{gapX:int,gapY:int}
	 */
	public static function sanitize_gaps( $value ): array {
		$value = is_array( $value ) ? $value : array();

		return array(
			'gapX' => min( self::MAX_GAP, max( 0, (int) ( $value['gapX'] ?? self::DEFAULT_GAPS['gapX'] ) ) ),
			'gapY' => min( self::MAX_GAP, max( 0, (int) ( $value['gapY'] ?? self::DEFAULT_GAPS['gapY'] ) ) ),
		);
	}

	/**
	 * Layout id of the page being rendered, or '' for screens without cards.
	 *
	 * @return string
	 */
	public static function current_layout(): string {
		$page = Route::current_page();

		return '' !== $page ? self::layout_for_page( $page ) : '';
	}

	/**
	 * Layout id that owns a page id.
	 *
	 * Most pages map to themselves; a few tabs share a module canvas.
	 *
	 * @param string $page Page id.
	 * @return string
	 */
	public static function layout_for_page( string $page ): string {
		$aliases = array(
			'image-rules'        => 'image',
			'image-thumb'        => 'thumb',
			'image-backup'       => 'backup',
			'storage-connection' => 's3',
			'storage-sync'       => 'sync',
			'storage-queue'    => 'queue',
			'storage-rewrite'    => 'rewrite',
			'storage-cost'       => 'cost',
			'files-zibll'        => 'files-space',
		);

		return $aliases[ $page ] ?? $page;
	}

	/**
	 * Row, column and span for one card, or null when the default applies.
	 *
	 * @param string $layout Layout id.
	 * @param string $card   Card id.
	 * @return array{0:int,1:int,2:int}|null
	 */
	public static function card( string $layout, string $card ): ?array {
		return self::PAGES[ $layout ]['cards'][ $card ] ?? null;
	}
}
