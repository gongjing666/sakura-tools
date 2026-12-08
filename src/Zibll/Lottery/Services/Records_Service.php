<?php
/**
 * Admin records and audit queries plus manual handling.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use RuntimeException;
use Throwable;
use WP_Error;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Events;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Requests;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Theme_Message;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Transaction;

/**
 * Reads requests/audit with filters and writes manual award decisions.
 */
final class Records_Service {

	/**
	 * Accepted award statuses.
	 */
	public const STATUSES = array( 'processing', 'awarded', 'card_ready', 'coupon_pending', 'coupon_ready', 'pending_claim', 'manual_pending', 'claim_submitted', 'shipped', 'fulfilled', 'cancelled', 'failed' );

	/**
	 * Accepted prize types.
	 */
	public const PRIZE_TYPES = array( 'none', 'points', 'balance', 'zib_card_pass', 'coupon', 'physical', 'virtual' );

	/**
	 * Manual target statuses.
	 */
	public const MANUAL_TARGETS = array( 'awarded', 'shipped', 'fulfilled', 'failed', 'manual_pending', 'cancelled' );

	/**
	 * Allowed manual source → target transitions.
	 *
	 * @var array<string,array<int,string>>
	 */
	public const TRANSITIONS = array(
		'awarded'        => array( 'fulfilled', 'failed' ),
		'card_ready'     => array( 'fulfilled', 'failed' ),
		'pending_claim'  => array( 'cancelled', 'failed' ),
		'claim_submitted'=> array( 'shipped', 'fulfilled', 'cancelled' ),
		'shipped'        => array( 'fulfilled', 'cancelled' ),
		'manual_pending' => array( 'fulfilled', 'cancelled' ),
		'processing'     => array( 'failed' ),
		'failed'         => array( 'manual_pending' ),
	);

	/**
	 * Dependencies.
	 *
	 * @var array<string,object>
	 */
	private array $deps;

	/**
	 * Store dependencies.
	 *
	 * @param Db           $db     Database contract.
	 * @param Schema       $schema Table gateway.
	 * @param Clock        $clock  Clock.
	 * @param Events       $events Events repository.
	 * @param Audit_Service $audit Audit.
	 * @param Rng_Service  $rng    Randomness.
	 */
	public function __construct( Db $db, Schema $schema, Clock $clock, Events $events, Audit_Service $audit, Rng_Service $rng, ?Claims_Service $claims = null, ?Transaction $tx = null, ?Requests $requests = null ) {
		$this->deps = array( 'db' => $db, 'schema' => $schema, 'clock' => $clock, 'events' => $events, 'audit' => $audit, 'rng' => $rng, 'claims' => $claims, 'tx' => $tx, 'requests' => $requests );
	}

	/**
	 * Paginated requests.
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return array<string,mixed>
	 */
	public function list( array $filters ): array {
		if ( ! $this->table_exists( 'requests' ) ) {
			return array( 'items' => array(), 'total' => 0, 'pages' => 1, 'page' => 1, 'per_page' => 50, 'stats' => array( 'filtered' => 0, 'normal' => 0, 'anomaly' => 0, 'anomaly_rate' => 0, 'pending_manual' => 0 ), 'filters' => $filters );
		}

		$range    = (string) ( $filters['range'] ?? '7d' );
		$per_page = (int) ( $filters['per_page'] ?? 50 );
		$per_page = in_array( $per_page, array( 20, 50, 100 ), true ) ? $per_page : 50;
		$page     = max( 1, min( 1000000, (int) ( $filters['page'] ?? 1 ) ) );
		$where    = array( '1=1' );
		$args     = array();

		$bounds = $this->bounds( $range, (string) ( $filters['start'] ?? '' ), (string) ( $filters['end'] ?? '' ) );
		if ( $bounds ) {
			if ( null !== $bounds[0] ) {
				$where[] = 'created_at>=%s';
				$args[]  = $bounds[0];
			}
			if ( null !== $bounds[1] ) {
				$where[] = 'created_at<%s';
				$args[]  = $bounds[1];
			}
		}

		$game = (string) ( $filters['game'] ?? '' );
		if ( in_array( $game, array( 'wheel', 'scratch', 'dice' ), true ) ) {
			$where[] = 'game=%s';
			$args[]  = $game;
		}
		$status = (string) ( $filters['status'] ?? '' );
		if ( in_array( $status, self::STATUSES, true ) ) {
			$where[] = 'award_status=%s';
			$args[]  = $status;
		}
		$type = (string) ( $filters['prize_type'] ?? '' );
		if ( in_array( $type, self::PRIZE_TYPES, true ) ) {
			$where[] = 'prize_type=%s';
			$args[]  = $type;
		}
		$user = trim( (string) ( $filters['user'] ?? '' ) );
		if ( '' !== $user ) {
			$user_id = ctype_digit( $user ) ? (int) $user : $this->user_id( $user );
			$where[] = 'user_id=%d';
			$args[]  = $user_id;
		}
		$request = trim( (string) ( $filters['request'] ?? '' ) );
		if ( '' !== $request ) {
			$where[] = 'request_uuid LIKE %s';
			$args[]  = $request . '%';
		}
		$anomaly = ! empty( $filters['anomaly'] );
		if ( $anomaly ) {
			$where[] = "(award_status='failed' OR error_message<>'')";
		}

		$table = $this->deps['schema']->table( 'requests' );
		$where_sql = implode( ' AND ', $where );
		$counts = $this->deps['db']->get_row(
			$this->deps['db']->prepare(
				"SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN award_status='failed' OR error_message<>'' THEN 1 ELSE 0 END),0) AS anomaly, COALESCE(SUM(CASE WHEN award_status='manual_pending' THEN 1 ELSE 0 END),0) AS pending FROM {$table} WHERE {$where_sql}",
				...$args
			)
		);
		$total = (int) ( $counts->total ?? 0 );
		$anomaly_total = (int) ( $counts->anomaly ?? 0 );
		$pending       = (int) ( $counts->pending ?? 0 );

		$offset = ( $page - 1 ) * $per_page;
		$items  = $this->deps['db']->get_results(
			$this->deps['db']->prepare(
				"SELECT id,request_uuid,user_id,game,prize_name,prize_type,prize_value,cost_type,cost_amount,award_status,request_status,error_message,created_at,settled_at FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d",
				...array_merge( $args, array( $per_page, $offset ) )
			)
		);

		return array(
			'items'   => $items,
			'total'   => $total,
			'pages'   => (int) ceil( $total / max( 1, $per_page ) ),
			'page'    => $page,
			'per_page' => $per_page,
			'stats'   => array(
				'filtered'       => $total,
				'normal'         => max( 0, $total - $anomaly_total ),
				'anomaly'        => $anomaly_total,
				'anomaly_rate'   => $total > 0 ? $anomaly_total / $total : 0.0,
				'pending_manual' => $pending,
			),
			'filters' => $filters,
		);
	}

	/**
	 * One request detail.
	 *
	 * @param int $id Request ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function detail( int $id ) {
		if ( ! $this->table_exists( 'requests' ) ) {
			return new WP_Error( 'record_not_found', __( '记录不存在。', 'sakura-imgopt' ), array( 'status' => 404 ) );
		}

		$table = $this->deps['schema']->table( 'requests' );
		$row   = $this->deps['db']->get_row( $this->deps['db']->prepare( "SELECT * FROM {$table} WHERE id=%d", $id ) );
		if ( ! $row ) {
			return new WP_Error( 'record_not_found', __( '记录不存在。', 'sakura-imgopt' ), array( 'status' => 404 ) );
		}

		$proof  = array();
		$result = json_decode( (string) ( $row->result_json ?? '' ), true );
		if ( is_array( $result ) && isset( $result['rng_proof'] ) && is_array( $result['rng_proof'] ) ) {
			$proof = array(
				'proof'  => $result['rng_proof'],
				'verify' => $this->deps['rng']->verify( $result['rng_proof'] ),
			);
		}

		$claim = null;
		if ( $this->table_exists( 'claims' ) ) {
			$table = $this->deps['schema']->table( 'claims' );
			$c_row = $this->deps['db']->get_row( $this->deps['db']->prepare( "SELECT * FROM {$table} WHERE request_id=%d LIMIT 1", $id ) );
			if ( $c_row ) {
				$decrypted = $this->deps['claims'] instanceof Claims_Service ? $this->deps['claims']->decrypt( (string) $c_row->claim_data, (int) $c_row->request_id, (int) $c_row->user_id ) : new WP_Error( 'claim_service_missing', __( '领取服务未装配。', 'sakura-imgopt' ) );
				$this->deps['audit']->record( 'claim', 'viewed', __( '查看领取信息', 'sakura-imgopt' ), array( 'request_id' => $id ), '', 0 );
				$claim     = array(
					'claim_status' => (string) $c_row->claim_status,
					'submitted_at' => (string) $c_row->submitted_at,
					'tracking'     => json_decode( (string) $c_row->tracking_data, true ) ?: array(),
					'data'         => is_wp_error( $decrypted ) ? array() : $decrypted,
					'error'        => is_wp_error( $decrypted ) ? $decrypted->get_error_code() : '',
				);
			}
		}

		return array(
			'request' => $row,
			'events'  => $this->deps['events']->for_request( $id ),
			'rng'     => $proof,
			'claim'   => $claim,
		);
	}

	/**
	 * Manual award decision.
	 *
	 * @param int   $id      Request ID.
	 * @param array $input   Input with status/note.
	 * @param int   $user_id Actor.
	 * @return array<string,mixed>|WP_Error
	 */
	public function update( int $id, array $input, int $user_id ) {
		if ( ! $this->table_exists( 'requests' ) ) {
			return new WP_Error( 'record_not_found', __( '记录不存在。', 'sakura-imgopt' ), array( 'status' => 404 ) );
		}

		$status = trim( (string) ( $input['award_status'] ?? $input['status'] ?? '' ) );
		if ( ! in_array( $status, self::MANUAL_TARGETS, true ) ) {
			return new WP_Error( 'record_status_invalid', __( '目标状态无效。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		$table = $this->deps['schema']->table( 'requests' );
		$tx    = $this->deps['tx'] instanceof Transaction ? $this->deps['tx'] : null;
		if ( $tx && ! $tx->begin() ) {
			return new WP_Error( 'record_update_failed', __( '无法启动记录事务。', 'sakura-imgopt' ), array( 'status' => 500 ) );
		}

		$tracking = array();

		try {
			$row = $this->deps['requests'] instanceof Requests
				? $this->deps['requests']->find_by_id_for_update( $id )
				: $this->deps['db']->get_row( $this->deps['db']->prepare( "SELECT * FROM {$table} WHERE id=%d" . ( $tx ? ' FOR UPDATE' : '' ), $id ) );
			if ( ! $row ) {
				if ( $tx ) {
					$tx->rollback();
				}
				return new WP_Error( 'record_not_found', __( '记录不存在。', 'sakura-imgopt' ), array( 'status' => 404 ) );
			}

			$current = (string) $row->award_status;
			$allowed = self::TRANSITIONS[ $current ] ?? array();
			if ( ! in_array( $status, $allowed, true ) ) {
				if ( $tx ) {
					$tx->rollback();
				}
				return new WP_Error( 'record_transition_invalid', __( '该记录当前状态不允许此操作。', 'sakura-imgopt' ), array( 'status' => 409 ) );
			}

			$note = mb_substr( wp_strip_all_tags( (string) ( $input['note'] ?? '' ) ), 0, 255 );
			$now  = $this->deps['clock']->now();

			// Shipping details live with the claim, not with the request row: the
			// winner's address is already there and the claim form is the natural
			// place to keep the parcel data.
			$tracking = self::tracking_from( is_array( $input['tracking'] ?? null ) ? $input['tracking'] : array() );
			if ( 'shipped' === $status && ( '' === $tracking['number'] || '' === $tracking['company_name'] ) ) {
				if ( $tx ) {
					$tx->rollback();
				}

				return new WP_Error( 'tracking_required', __( '请选择快递公司并填写运单号。', 'sakura-imgopt' ), array( 'status' => 400 ) );
			}

			$updated = $this->deps['db']->update(
				$table,
				array(
					'award_status'       => $status,
					'fulfillment_status' => in_array( $status, array( 'awarded', 'fulfilled' ), true ) ? 'delivered' : ( 'failed' === $status ? 'failed' : ( 'shipped' === $status ? 'shipped' : 'pending' ) ),
					'error_message'      => 'failed' === $status ? $note : '',
					'updated_at'         => $now,
				),
				array( 'id' => $id ),
				array( '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
			if ( false === $updated ) {
				throw new RuntimeException( __( '无法更新记录。', 'sakura-imgopt' ) );
			}

			if ( 'shipped' === $status && $this->table_exists( 'claims' ) ) {
				$tracking['shipped_at'] = '' !== $tracking['shipped_at'] ? $tracking['shipped_at'] : $now;
				$tracking['shipped_by'] = $user_id;
				$saved                  = $this->deps['claims'] instanceof Claims_Service
					? $this->deps['claims']->save_tracking( $id, (int) $row->user_id, $tracking, $now )
					: false;
				if ( ! $saved ) {
					throw new RuntimeException( __( '无法保存发货信息。', 'sakura-imgopt' ) );
				}
			}

			$this->deps['events']->add( $id, 'manual_action', 'success', array( 'status' => $status, 'note' => $note, 'actor' => $user_id ) );
			$this->deps['audit']->record( 'record', 'success', __( '人工处理中奖记录', 'sakura-imgopt' ), array( 'status' => $status, 'note' => $note ), (string) $row->request_uuid, $user_id );
			if ( $tx && ! $tx->commit() ) {
				throw new RuntimeException( __( '无法提交记录事务。', 'sakura-imgopt' ) );
			}
		} catch ( Throwable $exception ) {
			if ( $tx ) {
				$tx->rollback();
			}

			return new WP_Error( 'record_update_failed', $exception->getMessage(), array( 'status' => 500 ) );
		}

		if ( 'shipped' === $status ) {
			$this->notify_shipped( $row, $tracking );
		}

		return $this->detail( $id );
	}

	/**
	 * Normalise the shipping input into the record stored on the claim row.
	 *
	 * @param array<string,mixed> $input company_code/company_name/number/note.
	 * @return array{company_code:string,company_name:string,number:string,note:string,shipped_at:string}
	 */
	private static function tracking_from( array $input ): array {
		$number = preg_replace( '/\s+/', '', (string) ( $input['number'] ?? '' ) );

		return array(
			'kind'         => 'express',
			'company_code' => sanitize_key( (string) ( $input['company_code'] ?? '' ) ),
			'company_name' => mb_substr( trim( wp_strip_all_tags( (string) ( $input['company_name'] ?? '' ) ) ), 0, 40 ),
			'number'       => mb_substr( is_string( $number ) ? $number : '', 0, 40 ),
			'note'         => mb_substr( trim( wp_strip_all_tags( (string) ( $input['note'] ?? '' ) ) ), 0, 200 ),
			'shipped_at'   => '',
		);
	}

	/**
	 * Tell the winner the parcel is on its way.
	 *
	 * Uses the theme's message table when it is available; a bare WordPress
	 * install simply does not get the notification, but the status still changes.
	 *
	 * @param object              $row      Request row.
	 * @param array<string,mixed> $tracking Stored shipping record.
	 * @return void
	 */
	private function notify_shipped( object $row, array $tracking ): void {
		$user_id = (int) ( $row->user_id ?? 0 );
		$prize   = trim( (string) ( $row->prize_name ?? '' ) );
		$lines   = array( __( '你好，你抽中的实物奖品已经寄出，请注意查收。', 'sakura-imgopt' ) );

		if ( '' !== $prize ) {
			$lines[] = sprintf(
				/* translators: %s: prize name. */
				__( '奖品：%s', 'sakura-imgopt' ),
				esc_html( $prize )
			);
		}
		if ( '' !== (string) ( $tracking['company_name'] ?? '' ) ) {
			$lines[] = sprintf(
				/* translators: %s: express company. */
				__( '快递公司：%s', 'sakura-imgopt' ),
				esc_html( (string) $tracking['company_name'] )
			);
		}
		if ( '' !== (string) ( $tracking['number'] ?? '' ) ) {
			$lines[] = sprintf(
				/* translators: %s: tracking number. */
				__( '运单号：%s', 'sakura-imgopt' ),
				esc_html( (string) $tracking['number'] )
			);
		}
		if ( '' !== (string) ( $tracking['note'] ?? '' ) ) {
			$lines[] = sprintf(
				/* translators: %s: shipping note. */
				__( '备注：%s', 'sakura-imgopt' ),
				esc_html( (string) $tracking['note'] )
			);
		}

		$url = function_exists( 'zib_get_user_center_url' ) ? (string) zib_get_user_center_url( 'lottery' ) : ( \Sakura\ImageOptimizer\Zibll\Lottery\Frontend\Page::entry_url() ?: home_url( '/lucky/' ) );
		$lines[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( '查看我的抽奖中心', 'sakura-imgopt' ) . '</a>';

		Theme_Message::send( $user_id, __( '你的实物奖品已发货', 'sakura-imgopt' ), implode( '<br>', $lines ) );
	}

	/**
	 * Audit list.
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return array<string,mixed>
	 */
	public function audit_list( array $filters ): array {
		if ( ! $this->table_exists( 'audit' ) ) {
			return array( 'items' => array(), 'total' => 0, 'pages' => 1, 'page' => 1, 'per_page' => 50, 'stats' => array( 'filtered' => 0, 'successes' => 0, 'failures' => 0, 'failure_rate' => 0, 'event_types' => 0 ), 'filters' => $filters );
		}

		$per_page = (int) ( $filters['per_page'] ?? 50 );
		$per_page = in_array( $per_page, array( 20, 50, 100 ), true ) ? $per_page : 50;
		$page     = max( 1, min( 1000000, (int) ( $filters['page'] ?? 1 ) ) );
		$where    = array( '1=1' );
		$args     = array();

		$bounds = $this->bounds( (string) ( $filters['range'] ?? '7d' ), (string) ( $filters['start'] ?? '' ), (string) ( $filters['end'] ?? '' ) );
		if ( $bounds ) {
			if ( null !== $bounds[0] ) {
				$where[] = 'created_at>=%s';
				$args[]  = $bounds[0];
			}
			if ( null !== $bounds[1] ) {
				$where[] = 'created_at<%s';
				$args[]  = $bounds[1];
			}
		}
		$type = (string) ( $filters['event'] ?? '' );
		if ( '' !== $type ) {
			$where[] = 'event_type=%s';
			$args[]  = $type;
		}
		$status = (string) ( $filters['status'] ?? '' );
		if ( '' !== $status ) {
			$where[] = 'event_status=%s';
			$args[]  = $status;
		}
		$user = trim( (string) ( $filters['user'] ?? '' ) );
		if ( '' !== $user ) {
			$where[] = 'user_id=%d';
			$args[]  = ctype_digit( $user ) ? (int) $user : $this->user_id( $user );
		}
		$request = trim( (string) ( $filters['request'] ?? '' ) );
		if ( '' !== $request ) {
			$where[] = 'request_uuid LIKE %s';
			$args[]  = $request . '%';
		}

		$table = $this->deps['schema']->table( 'audit' );
		$where_sql = implode( ' AND ', $where );
		$counts = $this->deps['db']->get_row(
			$this->deps['db']->prepare(
				"SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN event_status='success' THEN 1 ELSE 0 END),0) AS successes, COALESCE(SUM(CASE WHEN event_status='failed' THEN 1 ELSE 0 END),0) AS failures, COUNT(DISTINCT event_type) AS event_types FROM {$table} WHERE {$where_sql}",
				...$args
			)
		);
		$total       = (int) ( $counts->total ?? 0 );
		$successes   = (int) ( $counts->successes ?? 0 );
		$failures    = (int) ( $counts->failures ?? 0 );
		$event_types = (int) ( $counts->event_types ?? 0 );
		$items = $this->deps['db']->get_results(
			$this->deps['db']->prepare( "SELECT id,request_uuid,user_id,event_type,event_status,message,context,created_at FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", ...array_merge( $args, array( $per_page, ( $page - 1 ) * $per_page ) ) )
		);

		return array(
			'items'    => $items,
			'total'    => $total,
			'pages'    => (int) ceil( $total / max( 1, $per_page ) ),
			'page'     => $page,
			'per_page' => $per_page,
			'stats'    => array(
				'filtered'     => $total,
				'successes'    => $successes,
				'failures'     => $failures,
				'failure_rate' => $total > 0 ? $failures / $total : 0.0,
				'event_types'  => $event_types,
			),
			'filters'  => $filters,
		);
	}

	/**
	 * One audit row.
	 *
	 * @param int $id Audit ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function audit_detail( int $id ) {
		if ( ! $this->table_exists( 'audit' ) ) {
			return new WP_Error( 'audit_not_found', __( '审计记录不存在。', 'sakura-imgopt' ), array( 'status' => 404 ) );
		}

		$table = $this->deps['schema']->table( 'audit' );
		$row   = $this->deps['db']->get_row( $this->deps['db']->prepare( "SELECT * FROM {$table} WHERE id=%d", $id ) );
		if ( ! $row ) {
			return new WP_Error( 'audit_not_found', __( '审计记录不存在。', 'sakura-imgopt' ), array( 'status' => 404 ) );
		}

		return array( 'audit' => $row );
	}

	/**
	 * Date window for one range option.
	 *
	 * Presets keep the historical whole-day behaviour. Custom accepts a date
	 * (Y-m-d) or a site-local timestamp (Y-m-d H:i[:s]) on either side, and a
	 * side may be missing — the caller only adds the clause it gets back. The
	 * end bound is exclusive: the whole selected day for a date, the following
	 * minute for a timestamp, so a 23:59 end still includes that minute.
	 *
	 * @param string $range today|7d|30d|all|custom.
	 * @param string $start Custom window start.
	 * @param string $end   Custom window end.
	 * @return array{0:string|null,1:string|null}|null Null when nothing constrains the range.
	 */
	private function bounds( string $range, string $start, string $end ): ?array {
		if ( 'custom' === $range ) {
			$from  = $this->moment( $start, false );
			$until = $this->moment( $end, true );

			if ( null === $from && null === $until ) {
				return null;
			}

			// 旧插件遇到反着填的起止会交换后查询；新弹窗不会产生这种输入，
			// 但直接调用 REST 的客户端仍可能，按同样语义兜住。
			if ( null !== $from && null !== $until && $from > $until ) {
				$from  = $this->moment( $end, false );
				$until = $this->moment( $start, true );
			}

			return array( $from, $until );
		}

		$today = $this->deps['clock']->today();
		$begin = match ( $range ) {
			'today' => $today,
			'7d'    => gmdate( 'Y-m-d', (int) strtotime( $today . ' -6 days' ) ),
			'30d'   => gmdate( 'Y-m-d', (int) strtotime( $today . ' -29 days' ) ),
			default => '',
		};
		if ( '' === $begin ) {
			return null;
		}

		return array( $begin . ' 00:00:00', gmdate( 'Y-m-d', (int) strtotime( $today . ' +1 day' ) ) . ' 00:00:00' );
	}

	/**
	 * Turn one custom-window side into an SQL bound.
	 *
	 * @param string $value  Date or timestamp from the request.
	 * @param bool   $is_end Whether this is the exclusive upper bound.
	 * @return string|null Null for an empty or malformed value.
	 */
	private function moment( string $value, bool $is_end ): ?string {
		$value = trim( $value );

		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', $value, $match ) ) {
			return null;
		}

		$year   = (int) $match[1];
		$month  = (int) $match[2];
		$day    = (int) $match[3];
		$hour   = isset( $match[4] ) ? (int) $match[4] : 0;
		$minute = isset( $match[5] ) ? (int) $match[5] : 0;
		$second = isset( $match[6] ) ? (int) $match[6] : 0;

		if ( ! checkdate( $month, $day, $year ) || $hour > 23 || $minute > 59 || $second > 59 ) {
			return null;
		}

		$date = sprintf( '%04d-%02d-%02d', $year, $month, $day );

		// Date only: the day itself for a start, the next midnight for an end.
		if ( ! isset( $match[4] ) ) {
			return $is_end
				? gmdate( 'Y-m-d', (int) strtotime( $date . ' +1 day' ) ) . ' 00:00:00'
				: $date . ' 00:00:00';
		}

		$moment = sprintf( '%s %02d:%02d:%02d', $date, $hour, $minute, $second );

		// Timestamp end: include the selected second (minute precision from the UI).
		return $is_end
			? gmdate( 'Y-m-d H:i:s', (int) strtotime( $moment . ( isset( $match[6] ) ? ' +1 second' : ' +1 minute' ) ) )
			: $moment;
	}

	/**
	 * Resolve a login/nickname to a user ID.
	 *
	 * @param string $needle Login or nickname.
	 * @return int
	 */
	private function user_id( string $needle ): int {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return 0;
		}

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_login=%s OR user_nicename=%s OR display_name=%s LIMIT 1", $needle, $needle, $needle ) );
	}

	/**
	 * Does a lottery table exist yet?
	 *
	 * @param string $key Schema key.
	 * @return bool
	 */
	private function table_exists( string $key ): bool {
		if ( Schema::runtime_ready() ) {
			return true;
		}

		$table = $this->deps['schema']->table( $key );

		return (bool) $this->deps['db']->get_var( $this->deps['db']->prepare( 'SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=%s', $table ) );
	}
}
