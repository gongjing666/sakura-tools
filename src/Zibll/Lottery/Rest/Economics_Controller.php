<?php
/**
 * REST reads for the economic self-check.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Rest;

use Sakura\ImageOptimizer\Admin\App_Manifest;
use Sakura\ImageOptimizer\Support\Rest_Route;
use Sakura\ImageOptimizer\Zibll\Lottery\Admin\Economics_Payload;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Economics_Report_Service;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET /zibll/lottery/economics and POST /zibll/lottery/economics/refresh.
 */
final class Economics_Controller {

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
			'/zibll/lottery/economics',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'read' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/economics/refresh',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'refresh' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
	}

	/**
	 * Reuse the economics page gate.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return App_Manifest::can_view( 'lottery-economics' );
	}

	/**
	 * GET the cached report.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function read( WP_REST_Request $request ) {
		unset( $request );

		return self::respond( false, false );
	}

	/**
	 * POST a forced recompute.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function refresh( WP_REST_Request $request ) {
		unset( $request );

		return self::respond( true, true );
	}

	/**
	 * Build the report and shape the response.
	 *
	 * @param bool $refresh Recompute.
	 * @param bool $notice  Attach the saved notice.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function respond( bool $refresh, bool $notice ) {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return new WP_Error( 'sakura_lottery_economics_unavailable', __( '无法读取网站数据库句柄。', 'sakura-imgopt' ), array( 'status' => 500 ) );
		}

		$report  = ( new Economics_Report_Service( Context::create( $wpdb ) ) )->report( $refresh );
		$payload = new Economics_Payload();
		$body    = array(
			'data'     => $report,
			'head'     => Economics_Payload::head_for( $report ),
			'sections' => $payload->sections( $report ),
		);
		if ( $notice ) {
			$body['notice'] = array(
				'tone' => 'success',
				'text' => __( '已重新测算。', 'sakura-imgopt' ),
			);
		}

		return rest_ensure_response( $body );
	}
}
