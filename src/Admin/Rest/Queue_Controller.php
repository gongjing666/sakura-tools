<?php
/**
 * REST endpoints for the queue-control island.
 *
 * The screen polls the snapshot route and posts row actions back as JSON, so
 * the page never reloads. Export stays on its admin-post handler: the REST
 * server encodes every response as JSON, which would wrap a CSV in quotes.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Admin\Rest;

use Sakura\ImageOptimizer\Admin\App_Manifest;
use Sakura\ImageOptimizer\Admin\Queue_Payload;
use Sakura\ImageOptimizer\S3\Delete_Jobs;
use Sakura\ImageOptimizer\Support\Rest_Route;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and answers the queue-control routes.
 */
final class Queue_Controller {

	/**
	 * Route namespace shared by every island.
	 */
	public const NS = 'sakura-tools/v1';

	/**
	 * Permission callback: the same tab gate as the page.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return App_Manifest::can_view( 'storage-queue' );
	}

	/**
	 * Register every route this controller owns.
	 */
	public static function register(): void {
		$args = self::query_args();

		Rest_Route::register(
			self::NS,
			'/storage/queue',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'read' ),
				'permission_callback' => array( self::class, 'can_manage' ),
				'args'                => $args,
			)
		);

		Rest_Route::register(
			self::NS,
			'/storage/queue/dispatch',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'dispatch' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		/*
		 * Releasing a held reservation is an operator ASSERTION, not a retry:
		 * the guard has no TTL, and neither a dead process nor HEAD proves a
		 * remote request stopped. The endpoint therefore only clears the gate;
		 * the operator re-sends from the upload block afterwards.
		 */
		Rest_Route::register(
			self::NS,
			'/storage/queue/release',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'release' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		Rest_Route::register(
			self::NS,
			'/storage/queue/(?P<action>retry|drop)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'mutate' ),
				'permission_callback' => array( self::class, 'can_manage' ),
				'args'                => array_merge(
					$args,
					array(
						'action' => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( 'retry', 'drop' ),
						),
					)
				),
			)
		);
	}

	/**
	 * One live snapshot for the poller.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function read( WP_REST_Request $request ): WP_REST_Response {
		$payload = new Queue_Payload();

		$per_page = self::per_page( $request );
		$snapshot = $payload->snapshot(
			self::state( $request ),
			self::page( $request ),
			$per_page,
			self::sort( $request ),
			self::dir( $request )
		);

		// Backwards compatible: the delete poller still reads the snapshot at the
		// top level. Only a caller that asks for an upload slice gets the wrapped
		// shape, so adding the pager cannot change the existing JSON contract.
		if ( ! $request->get_param( 'upage' ) && ! $request->get_param( 'uper_page' ) && ! $request->get_param( 'uresult' ) ) {
			return rest_ensure_response( $snapshot );
		}

		return rest_ensure_response(
			array(
				'snapshot' => $payload->snapshot(
					self::state( $request ),
					self::page( $request ),
					$per_page,
					self::sort( $request ),
					self::dir( $request )
				),
				// The upload pager rides the same poll: one request keeps both
				// blocks consistent, and paging uploads never reloads the page.
				// Shaped exactly like upload_snapshot() so the client merges it into
				// the same state: only `activity` changes, held/failed stay put.
				'upload'   => array_merge(
					$payload->upload_snapshot(),
					array(
						'activity' => $payload->upload_page(
							max( 1, (int) $request->get_param( 'upage' ) ),
							in_array( (int) $request->get_param( 'uper_page' ), array( 25, 50, 100 ), true ) ? (int) $request->get_param( 'uper_page' ) : 25,
							sanitize_key( (string) $request->get_param( 'uresult' ) ),
							sanitize_text_field( (string) $request->get_param( 'uq' ) ),
							sanitize_key( (string) $request->get_param( 'utype' ) ),
							absint( $request->get_param( 'udays' ) )
						),
					)
				),
			)
		);
	}

	/**
	 * Retry or drop the selected rows.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	/**
	 * Save the batch dispatch policy and return the refreshed slice.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function dispatch( WP_REST_Request $request ): WP_REST_Response {
		$input = $request->get_json_params();

		if ( ! is_array( $input ) || array() === $input ) {
			$input = (array) $request->get_params();
		}

		$policy  = \Sakura\ImageOptimizer\S3\Delete_Batch::save( $input );
		$payload = new Queue_Payload();
		$snap    = $payload->snapshot( 'all', 1, \Sakura\ImageOptimizer\S3\Delete_Batch::read()['batch_size'] );

		return rest_ensure_response(
			array(
				'policy' => $policy,
				'queued' => $snap['dispatch']['queued'] ?? array(),
			)
		);
	}

	public static function mutate( WP_REST_Request $request ) {
		$action = sanitize_key( (string) $request->get_param( 'action' ) );
		$ids    = self::ids( $request );

		if ( array() === $ids ) {
			return new WP_Error(
				'sakura_queue_none',
				__( '请先勾选要处理的队列记录。', 'sakura-imgopt' ),
				array( 'status' => 400 )
			);
		}

		$jobs     = new Delete_Jobs();
		$affected = 'retry' === $action ? $jobs->retry_ids( $ids ) : $jobs->drop_ids( $ids );
		$payload  = new Queue_Payload( $jobs );
		$snapshot = $payload->snapshot( self::state( $request ), self::page( $request ), self::per_page( $request ), self::sort( $request ), self::dir( $request ) );

		if ( 'retry' === $action ) {
			$message = $affected > 0
				? sprintf( /* translators: %s: number of rows. */ __( '已重排 %s 个任务。', 'sakura-imgopt' ), number_format_i18n( $affected ) )
				: __( '选中的记录都不能重排：只有排队中、失败或已放弃的记录可以重试。', 'sakura-imgopt' );
		} else {
			$message = $affected > 0
				? sprintf( /* translators: %s: number of rows. */ __( '已删除 %s 行队列记录。', 'sakura-imgopt' ), number_format_i18n( $affected ) )
				: __( '没有可删除的记录。', 'sakura-imgopt' );
		}

		return rest_ensure_response(
			array(
				'ok'       => true,
				'tone'     => $affected > 0 ? 'ok' : 'warn',
				'affected' => $affected,
				'message'  => $message,
				'snapshot' => $snapshot,
			)
		);
	}

	/**
	 * Clear one held reservation after the operator asserts it settled.
	 *
	 * Deliberately narrow: it takes the exact (resource_hash, token) pair the
	 * page displayed and deletes that one row. There is no bulk release and no
	 * timeout-based reclamation, because a reservation has no TTL and HEAD is
	 * not proof that a sent request stopped.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function release( WP_REST_Request $request ) {
		$resource = strtolower( trim( (string) $request->get_param( 'resource' ) ) );
		$token    = strtolower( trim( (string) $request->get_param( 'token' ) ) );

		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $resource ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			return new WP_Error(
				'sakura_queue_bad_reservation',
				__( '这条待核对记录的标识不合法，请刷新页面后重试。', 'sakura-imgopt' ),
				array( 'status' => 400 )
			);
		}

		$guard    = new \Sakura\ImageOptimizer\S3\Remote_Operation_Guard( '' );
		$released = $guard->acknowledge_settled( $resource, $token );
		$payload  = new Queue_Payload();

		return rest_ensure_response(
			array(
				'ok'       => $released,
				'tone'     => $released ? 'ok' : 'warn',
				'message'  => $released
					? __( '已解除这道锁。对象没有被重传，请回到上传队列点重传。', 'sakura-imgopt' )
					: __( '没有找到匹配的待核对记录，可能已经解除过了。', 'sakura-imgopt' ),
				'snapshot' => $payload->snapshot( self::state( $request ), self::page( $request ), self::per_page( $request ), self::sort( $request ), self::dir( $request ) ),
				'upload'   => $payload->upload_snapshot(),
			)
		);
	}
	/**
	 * Query args accepted by both routes.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function query_args(): array {
		return array(
			'state'    => array(
				'type'    => 'string',
				'default' => 'all',
				'enum'    => array( 'all', 'queued', 'running', 'done', 'dead', 'failed' ),
			),
			'page'     => array(
				'type'    => 'integer',
				'default' => 1,
				'minimum' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'default' => Queue_Payload::PER_PAGE,
				'enum'    => array( 25, 50, 100 ),
			),
			'sort'     => array(
				'type'    => 'string',
				'default' => '',
				'enum'    => array( '', 'id', 'created', 'ended' ),
			),
			'dir'      => array(
				'type'    => 'string',
				'default' => 'desc',
				'enum'    => array( 'asc', 'desc' ),
			),
		);
	}

	/**
	 * State filter from a request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function state( WP_REST_Request $request ): string {
		$state = sanitize_key( (string) $request->get_param( 'state' ) );

		return in_array( $state, array( 'queued', 'running', 'done', 'dead', 'failed' ), true ) ? $state : 'all';
	}

	/**
	 * Page number from a request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function page( WP_REST_Request $request ): int {
		return max( 1, (int) $request->get_param( 'page' ) );
	}

	/**
	 * Rows per page from a request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function per_page( WP_REST_Request $request ): int {
		$per_page = (int) $request->get_param( 'per_page' );

		return in_array( $per_page, array( 25, 50, 100 ), true ) ? $per_page : Queue_Payload::PER_PAGE;
	}

	/**
	 * Sortable column from a request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function sort( WP_REST_Request $request ): string {
		$sort = sanitize_key( (string) $request->get_param( 'sort' ) );

		return in_array( $sort, array( 'id', 'created', 'ended' ), true ) ? $sort : '';
	}

	/**
	 * Sort direction from a request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function dir( WP_REST_Request $request ): string {
		return 'asc' === strtolower( (string) $request->get_param( 'dir' ) ) ? 'asc' : 'desc';
	}

	/**
	 * Positive, de-duplicated ids from a JSON array or a comma-separated string.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<int,int>
	 */
	private static function ids( WP_REST_Request $request ): array {
		$raw = $request->get_param( 'ids' );

		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();

		foreach ( $raw as $id ) {
			$id = absint( $id );

			if ( $id > 0 ) {
				$out[ $id ] = $id;
			}

			if ( count( $out ) >= 200 ) {
				break;
			}
		}

		return array_values( $out );
	}
}
