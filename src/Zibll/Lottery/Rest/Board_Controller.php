<?php
/**
 * REST read/save/simulate for the dice board.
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
 * /zibll/lottery/board endpoints.
 */
final class Board_Controller {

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
			'/zibll/lottery/board',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'read' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'save' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
			)
		);
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/board/simulate',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'simulate' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
	}

	/**
	 * Reuse the pools page gate.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return App_Manifest::can_view( 'lottery-board' );
	}

	/**
	 * GET the board.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function read( WP_REST_Request $request ) {
		unset( $request );
		$out = self::service()->data();

		return rest_ensure_response( array( 'data' => $out ) );
	}

	/**
	 * POST a full board.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save( WP_REST_Request $request ) {
		$out = self::service()->save(
			array(
				'tiles'      => $request->get_param( 'tiles' ),
				'max_laps'   => $request->get_param( 'max_laps' ),
				'appearance' => $request->get_param( 'appearance' ),
				'animation'  => $request->get_param( 'animation' ),
				'baseline'   => $request->get_param( 'baseline' ),
			),
			get_current_user_id()
		);
		if ( is_wp_error( $out ) ) {
			return $out;
		}

		return rest_ensure_response(
			array(
				'data'   => $out,
				'notice' => array( 'tone' => 'success', 'text' => __( '棋盘已保存。', 'sakura-imgopt' ) ),
			)
		);
	}

	/**
	 * POST a simulation.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function simulate( WP_REST_Request $request ) {
		$tiles = $request->get_param( 'tiles' );
		$out   = self::service()->simulate(
			is_array( $tiles ) ? $tiles : null,
			(int) ( $request->get_param( 'rolls' ) ?? 200000 )
		);

		return is_wp_error( $out ) ? $out : rest_ensure_response( array( 'data' => $out ) );
	}

	/**
	 * Build the service from the composition root.
	 *
	 * @return \Sakura\ImageOptimizer\Zibll\Lottery\Services\Board_Service
	 */
	private static function service() {
		global $wpdb;

		return Context::create( $wpdb )->board_service();
	}
}
