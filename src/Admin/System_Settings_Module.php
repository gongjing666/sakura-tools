<?php
/**
 * System settings page: environment readout plus the shared layout style.
 *
 * @package Sakura_Image_Optimizer
 */

namespace Sakura\ImageOptimizer\Admin;

use Sakura\ImageOptimizer\Contracts\Module;
use Sakura\ImageOptimizer\Support\Error_Logger;
use Sakura\ImageOptimizer\Support\Hook_Loader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the top-level menu and renders the environment sheet.
 *
 * The page owns the `sakura-tools` slug so the plugin's first screen stays at
 * a stable address; the image optimizer moved to `sakura-tools-optimize`.
 *
 * Saving the two layout options moved to `POST /sakura-tools/v1/system/layout`
 * (see System_Layout_Settings) when the sheet became a React island: the
 * Settings API registration and the `Card_Form::guard_options()` call that used
 * to live here only existed to make an `options.php` form safe, and there is no
 * such form any more.
 */
class System_Settings_Module implements Module {

	/**
	 * Register hooks.
	 *
	 * @param Hook_Loader $hooks Hook loader.
	 */
	public function register_hooks( Hook_Loader $hooks ): void {
		$hooks->add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	// The menu is registered by Admin\Menu from Admin\Registry; this module only
	// owns the environment report screen.

	/**
	 * Render the page.
	 *
	 * The view keeps the page shell (title, status badge, actions) and prints the
	 * island mount point plus its bootstrap JSON; React takes over from there.
	 */
	public function render_system_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		try {
			$payload = App_Manifest::payload( 'system-settings' );
		} catch ( \Throwable $error ) {
			$this->render_failure( $error );

			return;
		}

		if ( null === $payload ) {
			$this->render_failure( new \RuntimeException( 'The system-settings route returned no payload.' ) );

			return;
		}

		try {
			require SAKURA_TOOLS_INC . 'views/system-settings.php';
		} catch ( \Throwable $error ) {
			/*
			 * The view prints the bootstrap, manifest, page head and skeleton.
			 * A failure in that second half must use the same searchable
			 * reference as a payload-builder failure instead of ending as an
			 * unlabelled PHP fatal.
			 */
			$this->render_failure( $error );
		}
	}

	/**
	 * Log a first-paint failure with a reference the operator can quote.
	 *
	 * @param \Throwable $error Failure.
	 * @return void
	 */
	private function render_failure( \Throwable $error ): void {
		$reference = Error_Logger::exception(
			'system-settings/render',
			$error,
			array(
				'page'   => 'system-settings',
				'route'  => 'admin.php?page=sakura-tools',
				'method' => 'GET',
				'user'   => get_current_user_id(),
			)
		);

		if ( function_exists( 'wp_die' ) ) {
			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: searchable error reference. */
						__( '环境概览加载失败，请查看站点错误日志。错误编号：%s', 'sakura-imgopt' ),
						$reference
					)
				),
				esc_html__( '环境概览加载失败', 'sakura-imgopt' ),
				array( 'response' => 500 )
			);
		}
	}

	/**
	 * Load the shared admin stack on this page only.
	 *
	 * The shell bundle itself is enqueued by Page_Assets::enqueue(); this screen
	 * keeps no bundle of its own.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_admin_assets( $hook ): void {
		if ( ! Registry::on( 'system' ) ) {
			return;
		}

		unset( $hook );
		Assets::enqueue_page();
	}
}
