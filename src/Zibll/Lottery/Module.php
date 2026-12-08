<?php
/**
 * Lottery module: REST draw endpoint and the /lucky front entry.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery;

use Sakura\ImageOptimizer\Contracts\Module as Module_Contract;
use Sakura\ImageOptimizer\Support\Hook_Loader;
use Sakura\ImageOptimizer\Zibll\Lottery\Frontend\Center;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Admission_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Budget_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Board_Simulator;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Draw_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Grant_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Prize_Picker;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Rng_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Settlement_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Wp_Redis_Connection;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Wp_Theme_Assets;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Wp_Transaction;

/**
 * Wires the lottery into WordPress without owning admin pages (Admin_Page does).
 */
final class Module implements Module_Contract {

	/**
	 * Front query var.
	 */
	public const QUERY_VAR = 'sakura_lottery';

	/**
	 * Register hooks.
	 *
	 * @param Hook_Loader $hooks Hook loader.
	 * @return void
	 */
	public function register_hooks( Hook_Loader $hooks ): void {
		$hooks->add_action( 'init', array( $this, 'register_rewrite' ) );
		$hooks->add_filter( 'query_vars', array( $this, 'query_vars' ) );
		$hooks->add_action( 'template_redirect', array( $this, 'maybe_render_center' ) );
		$hooks->add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		$hooks->add_action( 'sakura_lottery_process_grants', array( $this, 'process_grants' ) );
		$hooks->add_action( 'cli_init', array( \Sakura\ImageOptimizer\Zibll\Lottery\Support\Cli::class, 'register' ) );
		$hooks->add_action( 'admin_init', array( $this, 'maybe_install_admin' ) );

		( new Center() )->register_hooks( $hooks );
	}

	/**
	 * Repair schema/option on admin requests only for capable users.
	 *
	 * @return void
	 */
	public function maybe_install_admin(): void {
		if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) {
			\Sakura\ImageOptimizer\Zibll\Lottery\Lifecycle::maybe_install();
		}
	}

	/**
	 * Register the /lucky rewrite.
	 *
	 * @return void
	 */
	public function register_rewrite(): void {
		add_rewrite_rule( '^lucky/?$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
		if ( '1' !== (string) get_option( 'sakura_lottery_rewrite_version', '' ) ) {
			if ( function_exists( 'flush_rewrite_rules' ) ) {
				flush_rewrite_rules( false );
			}
			update_option( 'sakura_lottery_rewrite_version', '1', false );
		}
	}

	/**
	 * Allow the query var.
	 *
	 * @param array<int,string> $vars Vars.
	 * @return array<int,string>
	 */
	public function query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR;

		return $vars;
	}

	/**
	 * Render the front page for /lucky.
	 *
	 * @return void
	 */
	public function maybe_render_center(): void {
		if ( ! get_query_var( self::QUERY_VAR ) ) {
			return;
		}
		if ( ! \Sakura\ImageOptimizer\Zibll\License::is_zibll_theme() ) {
			status_header( 404 );

			return;
		}

		\Sakura\ImageOptimizer\Zibll\Lottery\Frontend\Assets::enqueue();

		require dirname( __DIR__, 3 ) . '/includes/views/lottery-center.php';
		exit;
	}

	/**
	 * Register the draw route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		\Sakura\ImageOptimizer\Zibll\Lottery\Rest\Settings_Controller::register();
		\Sakura\ImageOptimizer\Zibll\Lottery\Rest\Pools_Controller::register();
		\Sakura\ImageOptimizer\Zibll\Lottery\Rest\Board_Controller::register();
		\Sakura\ImageOptimizer\Zibll\Lottery\Rest\Fulfillment_Controller::register();
		\Sakura\ImageOptimizer\Zibll\Lottery\Rest\Records_Controller::register();
		\Sakura\ImageOptimizer\Zibll\Lottery\Rest\Frontend_Controller::register();
		\Sakura\ImageOptimizer\Zibll\Lottery\Rest\Environment_Controller::register();
		\Sakura\ImageOptimizer\Zibll\Lottery\Rest\Economics_Controller::register();

		\Sakura\ImageOptimizer\Zibll\Lottery\Rest\Draw_Controller::register();
	}

	/**
	 * WP-Cron entry for the grant worker.
	 *
	 * @return void
	 */
	public function process_grants(): void {
		global $wpdb;

		Context::create( $wpdb )->grant_service()->process( 20 );
	}
}
