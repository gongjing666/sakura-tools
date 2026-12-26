<?php
/**
 * REST saves for the lottery settings cards.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Rest;

use InvalidArgumentException;
use Sakura\ImageOptimizer\Admin\App_Manifest;
use Sakura\ImageOptimizer\Support\Rest_Route;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * POST /zibll/lottery/settings — one card per request, whitelisted server-side.
 */
final class Settings_Controller {

	/**
	 * Route namespace.
	 */
	private const NS = 'sakura-tools/v1';

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public static function register(): void {
		Rest_Route::register(
			self::NS,
			'/zibll/lottery/settings',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'save' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
	}

	/**
	 * Reuse the center page gate.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return App_Manifest::can_view( 'lottery-rules' );
	}

	/**
	 * Save one card.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save( WP_REST_Request $request ) {
		$card   = sanitize_key( (string) $request->get_param( 'card' ) );
		$fields = $request->get_param( 'fields' );

		if ( ! is_array( $fields ) ) {
			return new WP_Error( 'sakura_lottery_fields', __( '设置参数不完整。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}
		if ( ! isset( Settings::CARDS[ $card ] ) ) {
			return new WP_Error( 'sakura_lottery_card', __( '未知的设置卡片。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		try {
			$clean = ( new Settings() )->save_card( $card, $fields );
		} catch ( InvalidArgumentException $exception ) {
			return new WP_Error( 'sakura_lottery_card', $exception->getMessage(), array( 'status' => 400 ) );
		}

		$values = array_intersect_key( $clean, array_flip( Settings::CARDS[ $card ] ) );

		return rest_ensure_response(
			array(
				'sections' => array(
					$card => array( 'values' => $values ),
				),
				'notice'   => array(
					'tone' => 'success',
					'text' => __( '已保存。', 'sakura-imgopt' ),
				),
			)
		);
	}
}
