<?php
/**
 * REST reads and writes for lottery pools.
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
 * /zibll/lottery/pools/{game} endpoints.
 */
final class Pools_Controller {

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
			'/zibll/lottery/pools/(?P<game>[a-z]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'read' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/pools/(?P<game>[a-z]+)/draft',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'draft' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		// The id travels in the body so the payload can hand the island one absolute
		// URL: building `…/items/{id}/toggle` in JSX would violate 14 §3.
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/pools/(?P<game>[a-z]+)/toggle',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'toggle' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/pools/(?P<game>[a-z]+)/toggle-batch',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'toggle_batch' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/pools/(?P<game>[a-z]+)/items/(?P<id>\d+)/toggle',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'toggle' ),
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
		return App_Manifest::can_view( 'lottery-pools' );
	}

	/**
	 * GET one pool.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function read( WP_REST_Request $request ) {
		$out = self::service()->data( (string) $request->get_param( 'game' ) );

		return is_wp_error( $out ) ? $out : rest_ensure_response( array( 'data' => $out ) );
	}

	/**
	 * POST a full draft.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function draft( WP_REST_Request $request ) {
		$items    = $request->get_param( 'items' );
		$baseline = (string) $request->get_param( 'baseline' );
		if ( ! is_array( $items ) ) {
			return new WP_Error( 'pool_items_missing', __( '奖池数据不完整。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		$out = self::service()->save_draft( (string) $request->get_param( 'game' ), $items, $baseline, get_current_user_id() );
		if ( is_wp_error( $out ) ) {
			return $out;
		}

		return rest_ensure_response(
			array(
				'data'    => $out,
				'notice'  => array( 'tone' => 'success', 'text' => __( '奖池已保存。', 'sakura-imgopt' ) ),
			)
		);
	}

	/**
	 * POST one toggle.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function toggle( WP_REST_Request $request ) {
		$out = self::service()->toggle(
			(string) $request->get_param( 'game' ),
			(int) $request->get_param( 'id' ),
			(bool) $request->get_param( 'enabled' ),
			(string) $request->get_param( 'baseline' ),
			get_current_user_id()
		);
		if ( is_wp_error( $out ) ) {
			return $out;
		}

		return rest_ensure_response(
			array(
				'data'   => $out,
				'notice' => array( 'tone' => 'success', 'text' => __( '已更新。', 'sakura-imgopt' ) ),
			)
		);
	}

	/**
	 * POST one batch enable/disable.
	 *
	 * The ids travel in the body (14 §3: the island only gets absolute URLs), and
	 * the whole batch runs in one transaction with one snapshot and one audit row.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function toggle_batch( WP_REST_Request $request ) {
		$ids = $request->get_param( 'ids' );
		if ( ! is_array( $ids ) ) {
			return new WP_Error( 'pool_items_missing', __( '请先选择奖池条目。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		$out = self::service()->toggle_many(
			(string) $request->get_param( 'game' ),
			$ids,
			(bool) $request->get_param( 'enabled' ),
			(string) $request->get_param( 'baseline' ),
			get_current_user_id()
		);
		if ( is_wp_error( $out ) ) {
			return $out;
		}

		return rest_ensure_response(
			array(
				'data'   => $out,
				'notice' => array( 'tone' => 'success', 'text' => __( '已批量更新奖池条目。', 'sakura-imgopt' ) ),
			)
		);
	}

	/**
	 * Build the service from the composition root.
	 *
	 * @return \Sakura\ImageOptimizer\Zibll\Lottery\Services\Pool_Service
	 */
	private static function service() {
		global $wpdb;

		return Context::create( $wpdb )->pool_service();
	}
}
