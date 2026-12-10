<?php
/**
 * Lottery admin screens: six renderers and the shared asset hook.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Admin;

use Sakura\ImageOptimizer\Admin\Assets;
use Sakura\ImageOptimizer\Admin\Registry;
use Sakura\ImageOptimizer\Admin\Payload_Contract;
use Sakura\ImageOptimizer\Contracts\Module;
use Sakura\ImageOptimizer\Support\Hook_Loader;

/**
 * Renderers only; payloads live in the six Payload classes.
 */
final class Admin_Module implements Module {

	/**
	 * Every lottery tab, in menu order.
	 */
	private const TABS = array( 'environment', 'rules', 'pools', 'board', 'fulfillment', 'records', 'audit', 'economics' );

	/**
	 * Register the asset hook.
	 *
	 * @param Hook_Loader $hooks Hook loader.
	 * @return void
	 */
	public function register_hooks( Hook_Loader $hooks ): void {
		$hooks->add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	/**
	 * Render lottery-environment.
	 *
	 * @return void
	 */
	public function render_environment(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 放置由形态推导（03 §10.2.0）：抽奖页也必须过契约归一化，
		// 否则 Layout::plan() 算不到这一页，卡片仍按手写 span 摆放。
		$data = Payload_Contract::normalize( ( new Environment_Payload() )->build(), 'lottery-environment' );

		require dirname( __DIR__, 4 ) . '/includes/views/lottery-environment-island.php';
	}

	/**
	 * Render lottery-rules.
	 *
	 * @return void
	 */
	public function render_rules(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 放置由形态推导（03 §10.2.0）：抽奖页也必须过契约归一化，
		// 否则 Layout::plan() 算不到这一页，卡片仍按手写 span 摆放。
		$data = Payload_Contract::normalize( ( new Rules_Payload() )->build(), 'lottery-rules' );

		require dirname( __DIR__, 4 ) . '/includes/views/lottery-rules-island.php';
	}

	/**
	 * Render lottery-pools.
	 *
	 * @return void
	 */
	public function render_pools(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 放置由形态推导（03 §10.2.0）：抽奖页也必须过契约归一化，
		// 否则 Layout::plan() 算不到这一页，卡片仍按手写 span 摆放。
		$data = Payload_Contract::normalize( ( new Pools_Payload() )->build(), 'lottery-pools' );

		require dirname( __DIR__, 4 ) . '/includes/views/lottery-pools-island.php';
	}

	/**
	 * Render lottery-board.
	 *
	 * @return void
	 */
	public function render_board(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 放置由形态推导（03 §10.2.0）：抽奖页也必须过契约归一化，
		// 否则 Layout::plan() 算不到这一页，卡片仍按手写 span 摆放。
		$data = Payload_Contract::normalize( ( new Board_Payload() )->build(), 'lottery-board' );

		require dirname( __DIR__, 4 ) . '/includes/views/lottery-board-island.php';
	}

	/**
	 * Render lottery-fulfillment (发货与物流).
	 *
	 * @return void
	 */
	public function render_fulfillment(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 放置由形态推导（03 §10.2.0）：抽奖页也必须过契约归一化，
		// 否则 Layout::plan() 算不到这一页，卡片仍按手写 span 摆放。
		$data = Payload_Contract::normalize( ( new Fulfillment_Payload() )->build(), 'lottery-fulfillment' );

		require dirname( __DIR__, 4 ) . '/includes/views/lottery-fulfillment-island.php';
	}

	/**
	 * Render lottery-records.
	 *
	 * @return void
	 */
	public function render_records(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 放置由形态推导（03 §10.2.0）：抽奖页也必须过契约归一化，
		// 否则 Layout::plan() 算不到这一页，卡片仍按手写 span 摆放。
		$data = Payload_Contract::normalize( ( new Records_Payload() )->build(), 'lottery-records' );

		require dirname( __DIR__, 4 ) . '/includes/views/lottery-records-island.php';
	}

	/**
	 * Render lottery-audit.
	 *
	 * @return void
	 */
	public function render_audit(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 放置由形态推导（03 §10.2.0）：抽奖页也必须过契约归一化，
		// 否则 Layout::plan() 算不到这一页，卡片仍按手写 span 摆放。
		$data = Payload_Contract::normalize( ( new Audit_Payload() )->build(), 'lottery-audit' );

		require dirname( __DIR__, 4 ) . '/includes/views/lottery-audit-island.php';
	}

	/**
	 * Render lottery-economics.
	 *
	 * @return void
	 */
	public function render_economics(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 放置由形态推导（03 §10.2.0）：抽奖页也必须过契约归一化，
		// 否则 Layout::plan() 算不到这一页，卡片仍按手写 span 摆放。
		$data = Payload_Contract::normalize( ( new Economics_Payload() )->build(), 'lottery-economics' );

		require dirname( __DIR__, 4 ) . '/includes/views/lottery-economics-island.php';
	}

	/**
	 * Enqueue the shared admin stack on any lottery tab.
	 *
	 * @return void
	 */
	public function enqueue_admin_assets(): void {
		foreach ( self::TABS as $tab ) {
			if ( Registry::on( 'lottery', $tab ) ) {
				Assets::enqueue_page();
				return;
			}
		}
	}
}
