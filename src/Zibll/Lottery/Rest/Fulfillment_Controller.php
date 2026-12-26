<?php
/**
 * REST for the fulfillment queue (发货与物流).
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Rest;

use Sakura\ImageOptimizer\Admin\App_Manifest;
use Sakura\ImageOptimizer\Support\Rest_Route;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Fulfillment_Service;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * One endpoint for the whole page: `GET ?id=` reads one item, plain `GET` lists
 * the queue, `POST` runs an action. Keeping the id in the query/body means the
 * React side never has to build a URL from the bootstrap one.
 */
final class Fulfillment_Controller {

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
			'/zibll/lottery/fulfillment',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'read' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'act' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
			)
		);
	}

	/**
	 * Reuse the page gate.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return App_Manifest::can_view( 'lottery-fulfillment' );
	}

	/**
	 * GET /fulfillment — one item when `id` is given, otherwise the queue.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function read( WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );

		if ( $id > 0 ) {
			$item = self::service()->detail( $id );

			return is_wp_error( $item ) ? $item : rest_ensure_response( array( 'data' => $item ) );
		}

		return rest_ensure_response(
			array( 'data' => self::service()->queue( self::filters( $request ) ) )
		);
	}

	/**
	 * POST /fulfillment — ship / deliver / complete / cancel.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function act( WP_REST_Request $request ) {
		$id      = (int) $request->get_param( 'id' );
		$action  = sanitize_key( (string) $request->get_param( 'action' ) );
		$actor   = (int) get_current_user_id();
		$service = self::service();

		switch ( $action ) {
			case 'ship':
				$out    = $service->ship(
					$id,
					array(
						'company_code' => (string) $request->get_param( 'company_code' ),
						'company_name' => (string) $request->get_param( 'company_name' ),
						'number'       => (string) $request->get_param( 'number' ),
						'note'         => (string) $request->get_param( 'note' ),
					),
					$actor
				);
				$notice = __( '发货信息已保存，已通知中奖用户。', 'sakura-imgopt' );
				break;
			case 'deliver':
				$out    = $service->deliver(
					$id,
					array(
						'mode'     => (string) $request->get_param( 'mode' ),
						'content'  => (string) $request->get_param( 'content' ),
						'note'     => (string) $request->get_param( 'note' ),
						'proof_id' => (int) $request->get_param( 'proof_id' ),
					),
					$actor
				);
				$notice = __( '发放信息已保存，已通知中奖用户。', 'sakura-imgopt' );
				break;
			case 'complete':
				$out    = $service->complete( $id, $actor );
				$notice = __( '已标记签收。', 'sakura-imgopt' );
				break;
			case 'cancel':
				$out    = $service->cancel( $id, $actor );
				$notice = __( '记录已取消。', 'sakura-imgopt' );
				break;
			default:
				return new WP_Error( 'fulfillment_action_invalid', __( '未知的发货操作。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		if ( is_wp_error( $out ) ) {
			return $out;
		}

		return rest_ensure_response(
			array(
				'data'   => $out,
				'stats'  => $service->stats(),
				'notice' => array( 'tone' => 'success', 'text' => $notice ),
			)
		);
	}

	/**
	 * Query-string filters.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	private static function filters( WP_REST_Request $request ): array {
		$keys = array( 'type', 'status', 'range', 'start', 'end', 'keyword', 'per_page', 'page' );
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
	 * Shared service.
	 *
	 * @return Fulfillment_Service
	 */
	private static function service(): Fulfillment_Service {
		global $wpdb;

		return Context::create( $wpdb )->fulfillment_service();
	}
}
