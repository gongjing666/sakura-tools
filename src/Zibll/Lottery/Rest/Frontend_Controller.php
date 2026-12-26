<?php
/**
 * Front-end REST for /lucky: page state, config refresh, records and claims.
 *
 * Every response uses the public { success, data } envelope; errors stay WP_Error
 * so the island reads data.message. The page state is built by one read model so
 * the bootstrap and /page can never disagree.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Rest;

use Sakura\ImageOptimizer\Support\Rest_Route;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;
use Sakura\ImageOptimizer\Zibll\Lottery\Frontend\Center;
use Sakura\ImageOptimizer\Zibll\Lottery\Frontend\State;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Public front-of-site routes.
 */
final class Frontend_Controller {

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
			'/lottery/page',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'page' ),
				'permission_callback' => '__return_true',
			)
		);
		Rest_Route::register(
			self::NS,
			'/lottery/config',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'config' ),
				'permission_callback' => '__return_true',
			)
		);
		Rest_Route::register(
			self::NS,
			'/lottery/records',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'records' ),
				'permission_callback' => array( __CLASS__, 'logged_in' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/lottery/center/rows',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'center_rows' ),
				'permission_callback' => array( __CLASS__, 'logged_in' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/lottery/center/summary',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'center_summary' ),
				'permission_callback' => array( __CLASS__, 'logged_in' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/lottery/claim',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'claim' ),
				'permission_callback' => array( __CLASS__, 'logged_in' ),
			)
		);
	}

	/**
	 * Logged-in only.
	 *
	 * @return bool
	 */
	public static function logged_in(): bool {
		return is_user_logged_in();
	}

	/**
	 * GET the whole page state.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function page( WP_REST_Request $request ): WP_REST_Response {
		$state = self::state();

		return rest_ensure_response( array( 'success' => true, 'data' => $state->build() ) );
	}

	/**
	 * GET the light refresh.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function config( WP_REST_Request $request ): WP_REST_Response {
		$state = self::state();

		return rest_ensure_response( array( 'success' => true, 'data' => $state->config() ) );
	}

	/**
	 * GET my records with visitor-facing labels.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function records( WP_REST_Request $request ): WP_REST_Response {
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );
		$per_page = (int) ( $request->get_param( 'per_page' ) ?? 20 );
		$per_page = in_array( $per_page, array( 10, 20, 50 ), true ) ? $per_page : 20;

		global $wpdb;
		$ctx    = Context::create( $wpdb );
		$state  = new State( $ctx );
		$result = $ctx->requests()->recent_for_user( (int) get_current_user_id(), $page, $per_page );
		$total  = (int) $result['total'];
		$items  = array();

		foreach ( (array) $result['items'] as $row ) {
			$type  = (string) $row->prize_type;
			$value = (float) $row->prize_value;
			$items[] = array(
				'id'         => (int) $row->id,
				'time'       => (string) mysql2date( 'Y-m-d H:i', (string) $row->created_at ),
				'game'       => (string) $row->game,
				'game_label' => $state->game_label( (string) $row->game ),
				'prize'      => 'none' === $type && $value > 0
					? __( '谢谢参与', 'sakura-imgopt' )
					: ( '' !== (string) $row->prize_name ? (string) $row->prize_name : __( '谢谢参与', 'sakura-imgopt' ) ),
				'type'       => $type,
				'type_label' => $state->prize_type_label( $type ),
				'status'     => $state->status_label( $type, $value, (string) $row->award_status ),
			);
		}

		return rest_ensure_response(
			array(
				'success' => true,
				'data'    => array(
					'items'    => $items,
					'total'    => $total,
					'pages'    => (int) ceil( $total / $per_page ),
					'page'     => $page,
					'has_more' => $page < (int) ceil( $total / $per_page ),
				),
			)
		);
	}

	/**
	 * GET one page of the user-center tab as server-rendered rows.
	 *
	 * The tab keeps its row formatting in PHP; this endpoint only paginates,
	 * so a new status label or prize type is added once and both the first
	 * paint and "load more" get it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function center_rows( WP_REST_Request $request ): WP_REST_Response {
		$view = sanitize_key( (string) ( $request->get_param( 'view' ) ?? 'all' ) );
		$page = max( 1, min( 1000000, (int) ( $request->get_param( 'page' ) ?? 1 ) ) );
		$per_page = (int) ( $request->get_param( 'per_page' ) ?? Center::PER_PAGE );
		$filter = sanitize_key( (string) ( $request->get_param( 'filter' ) ?? 'all' ) );

		return rest_ensure_response(
			array(
				'success' => true,
				'data'    => ( new Center() )->page( $view, $page, $per_page, $filter ),
			)
		);
	}

	/**
	 * GET /lottery/center/summary — hero counters for the refresh button.
	 *
	 * @return WP_REST_Response
	 */
	public static function center_summary(): WP_REST_Response {
		return rest_ensure_response(
			array(
				'success' => true,
				'data'    => ( new Center() )->summary(),
			)
		);
	}

	/**
	 * POST a claim (delivery address for physical prizes, receiving account for
	 * virtual ones).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function claim( WP_REST_Request $request ) {
		global $wpdb;

		$result = Context::create( $wpdb )->claims_service()->submit(
			(int) get_current_user_id(),
			(int) $request->get_param( 'request_id' ),
			array(
				'name'    => $request->get_param( 'name' ),
				'phone'   => $request->get_param( 'phone' ),
				'address' => $request->get_param( 'address' ),
				'account' => $request->get_param( 'account' ),
				'note'    => $request->get_param( 'note' ),
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response(
			array(
				'success' => true,
				'data'    => array(
					'message'      => (string) ( $result['message'] ?? __( '领取信息已提交。', 'sakura-imgopt' ) ),
					'claim_status' => (string) ( $result['claim_status'] ?? 'submitted' ),
				),
			)
		);
	}

	/**
	 * Shared read model instance.
	 *
	 * @return State
	 */
	private static function state(): State {
		global $wpdb;

		return new State( Context::create( $wpdb ) );
	}
}
