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
				'upload-metrics' => array( 4, 1, 6 ),
				'monitoring' => array( 4, 7, 6 ),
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
			'order' => array( 'runtime', 'engine', 'checks', 'extensions', 'layout' ),
			'cards' => array(
				'runtime' => array( 1, 1, 6 ),
				'engine' => array( 1, 7, 6 ),
				'checks' => array( 2, 1, 6 ),
				'extensions' => array( 2, 7, 6 ),
				'layout' => array( 3, 1, 12 ),
			),
		),
		'image' => array(
			'order' => array( 'thumbs', 'rename', 'compress', 'bulk' ),
			'cards' => array(
				'thumbs' => array( 1, 1, 12 ),
				'rename' => array( 2, 1, 6 ),
				'compress' => array( 2, 7, 6 ),
				'bulk' => array( 3, 1, 12 ),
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
