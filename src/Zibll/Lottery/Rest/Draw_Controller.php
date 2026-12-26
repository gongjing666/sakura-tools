<?php
/**
 * Front-end draw endpoint.
 *
 * Extracted from Module so every front-end route lives in Rest/. The response is
 * the public { success, data } envelope the island reads: prize, board events,
 * randomness proof, refreshed assets/usages. Preview mode never writes.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Rest;

use Sakura\ImageOptimizer\Support\Rest_Route;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;
use Sakura\ImageOptimizer\Zibll\Lottery\Frontend\State;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Admission_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Draw_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Settlement_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Wp_Redis_Connection;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Wp_Transaction;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * POST /lottery/draw.
 */
final class Draw_Controller {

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
			'/lottery/draw',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'draw' ),
				'permission_callback' => static function (): bool {
					return is_user_logged_in();
				},
				'args'                => array(
					'game'       => array(
						'type'     => 'string',
						'required' => true,
					),
					'request_id' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Run one draw and shape the public response.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function draw( WP_REST_Request $request ) {
		global $wpdb;

		$user_id = (int) get_current_user_id();
		$game    = sanitize_key( (string) $request->get_param( 'game' ) );
		$uuid    = strtolower( (string) $request->get_param( 'request_id' ) );

		if ( ! Draw_Service::is_valid_uuid( $uuid ) ) {
			return new WP_Error( 'request_id_invalid', __( '请求标识无效，请刷新页面后重试。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}
		if ( ! in_array( $game, State::GAMES, true ) ) {
			return new WP_Error( 'game_invalid', __( '未知的游戏玩法。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		$ctx   = Context::create( $wpdb );
		$state = new State( $ctx );

		if ( $state->is_preview() ) {
			return new WP_Error( 'preview_mode', __( '管理员预览模式不会执行真实抽奖。', 'sakura-imgopt' ), array( 'status' => 403 ) );
		}

		$activity = $state->activity();
		if ( empty( $activity['open'] ) ) {
			return new WP_Error( (string) $activity['code'], (string) $activity['message'], array( 'status' => 403 ) );
		}
		if ( ! in_array( $game, $state->enabled_games(), true ) ) {
			return new WP_Error( 'game_disabled', __( '该玩法暂未开放。', 'sakura-imgopt' ), array( 'status' => 403 ) );
		}

		$snapshot = $ctx->snapshots()->current();
		if ( ! $snapshot ) {
			return new WP_Error( 'snapshot_unpublished', __( '抽奖配置尚未发布。', 'sakura-imgopt' ), array( 'status' => 503 ) );
		}

		$assets = $ctx->theme_assets();
		if ( method_exists( $assets, 'available' ) && ! $assets->available() ) {
			return new WP_Error( 'assets_unavailable', __( '子比资产服务暂不可用。', 'sakura-imgopt' ), array( 'status' => 503 ) );
		}

		$admission = new Admission_Service(
			Wp_Redis_Connection::from_object_cache(),
			$ctx->settings(),
			(string) wp_salt( 'nonce' ),
			(string) wp_salt( 'auth' )
		);
		$ticket = $admission->admit( $user_id, $game, $uuid, self::client_ip_hash(), (int) $snapshot->id );
		if ( is_wp_error( $ticket ) ) {
			return $ticket;
		}

		try {
			$out = self::draw_service( $ctx )->execute( $user_id, $game, $uuid, $admission );
		} finally {
			$admission->release( (string) ( $ticket['ticket'] ?? '' ), (int) $snapshot->id );
		}

		if ( is_wp_error( $out ) ) {
			return $out;
		}

		// Settlement hands back the row it just wrote, so the controller does not
		// have to SELECT the same request a second time to shape the response.
		$request_row = isset( $out['request'] ) && is_object( $out['request'] ) ? $out['request'] : $ctx->requests()->find_by_uuid( $uuid );
		$stored      = json_decode( (string) ( $request_row->result_json ?? '' ), true );
		$stored      = is_array( $stored ) ? $stored : array();
		$prize       = (object) ( $out['prize'] ?? array() );
		$payload     = isset( $out['award']['payload'] ) ? (array) $out['award']['payload'] : array();
		$games       = $state->enabled_games();
		$usages      = $state->usages( $user_id, $games );

		return rest_ensure_response(
			array(
				'success' => true,
				'data'    => array(
					'ok'         => true,
					'game'       => $game,
					'replayed'   => ! empty( $out['replayed'] ),
					'request_id' => (int) ( $out['request_id'] ?? 0 ),
					'settlement' => (string) ( $out['settlement'] ?? 'pending' ),
					'prize'      => array(
						'name'       => (string) ( $prize->name ?? '' ),
						'catalog_id' => isset( $stored['prize_catalog_id'] ) ? (int) $stored['prize_catalog_id'] : 0,
						'pool_item_id' => isset( $stored['pool_item_id'] ) ? (int) $stored['pool_item_id'] : 0,
						'type'       => (string) ( $prize->prize_type ?? '' ),
						'type_label' => $state->prize_type_label( (string) ( $prize->prize_type ?? '' ) ),
						'value'      => (float) ( $prize->prize_value ?? 0 ),
						'payload'    => $payload,
						'code'       => (string) ( $payload['card_num'] ?? $payload['code'] ?? '' ),
						'password'   => (string) ( $payload['password'] ?? '' ),
						'card_name'  => (string) ( $payload['card_name'] ?? '' ),
						'password_name' => (string) ( $payload['password_name'] ?? '' ),
					),
					'cost'       => $out['cost'] ?? null,
					'assets_at_cost' => $out['assets_at_cost'] ?? null,
					'board'      => $out['board'] ?? ( $stored['board'] ?? null ),
					'rng'        => array(
						'verified' => ! empty( $stored['rng_verified'] ),
						'method'   => (string) ( $stored['rng_method'] ?? '' ),
						'roll'     => isset( $stored['rng_roll'] ) ? (int) $stored['rng_roll'] : null,
						'total'    => isset( $stored['rng_total'] ) ? (int) $stored['rng_total'] : null,
						// Full commitment proof so the browser can recompute it.
						'proof'    => isset( $stored['rng_proof'] ) && is_array( $stored['rng_proof'] ) ? $stored['rng_proof'] : null,
					),
					'record'     => $request_row ? $state->record_row( $request_row ) : null,
					'assets'     => $state->asset_snapshot( $user_id ),
					'usages'     => $usages,
					'cost_notes' => $state->cost_notes( $games, $usages ),
					'total_used' => array_sum( array_column( $usages, 'total_used' ) ),
				),
			)
		);
	}

	/**
	 * Privacy-preserving client IP hash that respects a trusted reverse proxy.
	 *
	 * @return string
	 */
	private static function client_ip_hash(): string {
		$remote = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
		$ip     = $remote;
		$flags  = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
		if ( '' !== $remote && false === filter_var( $remote, FILTER_VALIDATE_IP, $flags ) ) {
			$forwarded  = (string) ( $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '' );
			$candidates = array();
			foreach ( explode( ',', $forwarded ) as $candidate ) {
				$candidate = trim( $candidate );
				if ( false !== filter_var( $candidate, FILTER_VALIDATE_IP, $flags ) ) {
					$candidates[] = $candidate;
				}
			}
			if ( $candidates ) {
				$ip = (string) end( $candidates );
			}
		}
		if ( function_exists( 'apply_filters' ) ) {
			$ip = (string) apply_filters( 'sakura_lottery_client_ip', $ip, $_SERVER );
		}

		return hash_hmac( 'sha256', $ip, (string) wp_salt( 'auth' ) );
	}

	/**
	 * Build the draw service from the context.
	 *
	 * @param Context $ctx Context.
	 * @return Draw_Service
	 */
	private static function draw_service( Context $ctx ): Draw_Service {
		return new Draw_Service(
			new Wp_Transaction( $ctx->wpdb() ),
			$ctx->requests(),
			$ctx->snapshots(),
			$ctx->settings(),
			$ctx->clock(),
			$ctx->rng(),
			new Audit_Service( $ctx->audit(), $ctx->clock() ),
			$ctx->board(),
			$ctx->settlement_service()
		);
	}
}
