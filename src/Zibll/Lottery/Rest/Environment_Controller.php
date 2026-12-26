<?php
/**
 * REST reads and the whitelisted repair action for the environment page.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Rest;

use Sakura\ImageOptimizer\Admin\App_Manifest;
use Sakura\ImageOptimizer\Support\Rest_Route;
use Sakura\ImageOptimizer\Zibll\Lottery\Admin\Environment_Payload;
use Sakura\ImageOptimizer\Zibll\Lottery\Admin\Environment_Service;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET /zibll/lottery/health and POST /zibll/lottery/repair.
 */
final class Environment_Controller {

	/**
	 * Route namespace.
	 */
	private const NS = 'sakura-tools/v1';

	/**
	 * Register both routes.
	 *
	 * @return void
	 */
	public static function register(): void {
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/health',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'read' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/repair',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'repair' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
	}

	/**
	 * Reuse the environment page gate.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return App_Manifest::can_view( 'lottery-environment' );
	}

	/**
	 * GET the current checks.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function read( WP_REST_Request $request ) {
		unset( $request );
		$service = Environment_Service::from_context();
		if ( ! $service ) {
			return new WP_Error( 'sakura_lottery_environment_unavailable', __( '无法读取网站数据库句柄。', 'sakura-imgopt' ), array( 'status' => 500 ) );
		}

		$checks  = $service->checks();
		$summary = $service->summary( $checks );

		return rest_ensure_response(
			array(
				'data' => array(
					'checks'   => $checks,
					'versions' => $service->versions(),
					'summary'  => $summary,
				),
				'head' => Environment_Payload::head_for( $summary ),
			)
		);
	}

	/**
	 * POST one repair step.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function repair( WP_REST_Request $request ) {
		$service = Environment_Service::from_context();
		if ( ! $service ) {
			return new WP_Error( 'sakura_lottery_environment_unavailable', __( '无法读取网站数据库句柄。', 'sakura-imgopt' ), array( 'status' => 500 ) );
		}

		$out = $service->repair( (string) $request->get_param( 'step' ) );
		if ( is_wp_error( $out ) ) {
			return $out;
		}

		return rest_ensure_response(
			array(
				'data'   => array(
					'checks'   => $out['checks'],
					'versions' => $out['versions'],
					'summary'  => $out['summary'],
				),
				'head'   => Environment_Payload::head_for( $out['summary'] ),
				'notice' => $out['notice'],
			)
		);
	}
}
