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
use Sakura\ImageOptimizer\Zibll\Lottery\Frontend\Page;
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
	 * Option holding the rewrite mode the current rules were generated for:
	 * `route` (plugin owns /lucky) or `page` (the canonical page owns it).
	 */
	public const REWRITE_OPTION = 'sakura_lottery_rewrite_version';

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
		Page::register_hooks( $hooks );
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
	 * Once a canonical page owns /lucky (the preferred slug), WordPress' page
	 * rewrite has to win: registering the plugin rule would shadow the page and
	 * serve the route shell instead. The rule is still registered when the page
	 * lives elsewhere (then maybe_render_center() redirects) or when no page
	 * exists (the route remains the entry).
	 *
	 * @return void
	 */
	public function register_rewrite(): void {
		$owns_route = Page::owns_route();

		if ( ! $owns_route ) {
			add_rewrite_rule( '^lucky/?$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
		}

		$mode = $owns_route ? 'page' : 'route';

		/*
		 * 页面接管 /lucky（或页面被删除、改了别名）时，规则必须在“没有插件
		 * 规则”的那一次请求里重写，否则会把上一次的规则再写回数据库。
		 */
		if ( $mode !== (string) get_option( self::REWRITE_OPTION, '' ) ) {
			if ( function_exists( 'flush_rewrite_rules' ) ) {
				flush_rewrite_rules( false );
			}
			update_option( self::REWRITE_OPTION, $mode, false );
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
	 * Route fallback for /lucky.
	 *
	 * With a canonical page the route only answers when the page lives at a
	 * different permalink: send visitors to the page and keep one canonical URL.
	 * Without a page it renders the shell as before.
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

		$page_id = Page::page_id();

		if ( $page_id > 0 ) {
			$target  = (string) get_permalink( $page_id );
			$request = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Path only, compared below.
			$path    = (string) wp_parse_url( $target, PHP_URL_PATH );

			if ( '' !== $target && '' !== $path && untrailingslashit( $request ) !== untrailingslashit( $path ) ) {
				wp_safe_redirect( $target, 301 );
				exit;
			}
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
