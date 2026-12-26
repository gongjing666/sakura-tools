<?php
/**
 * REST reads and manual handling for lottery records.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Rest;

use Sakura\ImageOptimizer\Admin\App_Manifest;
use Sakura\ImageOptimizer\Support\Rest_Route;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * /zibll/lottery/records and /audit endpoints.
 */
final class Records_Controller {

	/**
	 * Route namespace.
	 */
	private const NS = 'sakura-tools/v1';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public static function register(): void {
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/records',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_records' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/records/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'detail' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'update' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
			)
		);
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/audit',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_audit' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/audit/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'audit_detail' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
	}

	/**
	 * Reuse the records page gate.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return App_Manifest::can_view( 'lottery-records' );
	}

	/**
	 * GET /records.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function list_records( WP_REST_Request $request ) {
		$out = self::service()->list( self::filters( $request ) );

		return rest_ensure_response( array( 'data' => $out ) );
	}

	/**
	 * GET /records/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function detail( WP_REST_Request $request ) {
		$out = self::service()->detail( (int) $request->get_param( 'id' ) );

		return is_wp_error( $out ) ? $out : rest_ensure_response( array( 'data' => $out ) );
	}

	/**
	 * POST /records/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update( WP_REST_Request $request ) {
		$out = self::service()->update(
			(int) $request->get_param( 'id' ),
			array(
				'status' => $request->get_param( 'status' ),
				'note'   => $request->get_param( 'note' ),
				// Shipping details are only meaningful for a physical award; the
				// service ignores them otherwise.
				'tracking' => array(
					'company_code' => $request->get_param( 'company_code' ),
					'company_name' => $request->get_param( 'company_name' ),
					'number'       => $request->get_param( 'tracking_number' ),
					'note'         => $request->get_param( 'tracking_note' ),
				),
			),
			get_current_user_id()
		);
		if ( is_wp_error( $out ) ) {
			return $out;
		}

		return rest_ensure_response(
			array(
				'data'   => $out,
				'notice' => array( 'tone' => 'success', 'text' => __( '记录已更新。', 'sakura-imgopt' ) ),
			)
		);
	}

	/**
	 * GET /audit.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function list_audit( WP_REST_Request $request ) {
		$out = self::service()->audit_list( self::filters( $request ) );

		return rest_ensure_response( array( 'data' => $out ) );
	}

	/**
	 * GET /audit/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function audit_detail( WP_REST_Request $request ) {
		$out = self::service()->audit_detail( (int) $request->get_param( 'id' ) );

		return is_wp_error( $out ) ? $out : rest_ensure_response( array( 'data' => $out ) );
	}

	/**
	 * Query-string filters shared by both lists.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	private static function filters( WP_REST_Request $request ): array {
		$keys = array( 'range', 'start', 'end', 'game', 'status', 'prize_type', 'user', 'request', 'anomaly', 'per_page', 'page', 'event' );
		$out  = array();
		foreach ( $keys as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * Build the service.
	 *
	 * @return \Sakura\ImageOptimizer\Zibll\Lottery\Services\Records_Service
	 */
	private static function service() {
		global $wpdb;

		return Context::create( $wpdb )->records_service();
	}
}
