<?php
/**
 * Physical and virtual prize fulfillment queue.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Theme_Message;
use WP_Error;

/**
 * Owns the "needs a human" half of the lottery: everything that is not paid out
 * by the settlement service itself (points, balance, card passwords, coupons).
 *
 * Physical prizes are shipped with a carrier and a tracking number; virtual
 * prizes (memberships, accounts, netdisk codes) are handed over as delivery
 * content. Both wait in the same queue, both end in `fulfilled`, and both need
 * the winner's claim before an operator can act — which is why this service
 * decrypts the claim on demand instead of listing addresses in bulk.
 */
final class Fulfillment_Service {

	/**
	 * Award statuses the queue understands.
	 */
	public const STATUSES = array( 'pending_claim', 'manual_pending', 'claim_submitted', 'shipped', 'fulfilled', 'cancelled' );

	/**
	 * Statuses that still need someone to act.
	 */
	public const OPEN_STATUSES = array( 'pending_claim', 'manual_pending', 'claim_submitted', 'shipped' );

	/**
	 * Page sizes.
	 */
	private const PER_PAGES = array( 20, 50, 100 );

	/**
	 * Dependencies.
	 *
	 * @var array<string,mixed>
	 */
	private array $deps;

	/**
	 * Store dependencies.
	 *
	 * @param Db              $db          Database contract.
	 * @param Schema          $schema      Table gateway.
	 * @param Clock           $clock       Clock.
	 * @param Records_Service $records     State machine owner.
	 * @param Claims_Service  $claims      Claim storage.
	 * @param string          $users_table WordPress users table.
	 */
	public function __construct( Db $db, Schema $schema, Clock $clock, Records_Service $records, Claims_Service $claims, string $users_table ) {
		$this->deps = array(
			'db'          => $db,
			'schema'      => $schema,
			'clock'       => $clock,
			'records'     => $records,
			'claims'      => $claims,
			'users_table' => $users_table,
		);
	}

	/**
	 * One page of the fulfillment queue plus its counters.
	 *
	 * @param array<string,mixed> $filters type/status/range/per_page/page/keyword.
	 * @return array<string,mixed>
	 */
	public function queue( array $filters ): array {
		$requests = $this->deps['schema']->table( 'requests' );
		$claims   = $this->deps['schema']->table( 'claims' );

		$per_page = (int) ( $filters['per_page'] ?? 20 );
		$per_page = in_array( $per_page, self::PER_PAGES, true ) ? $per_page : 20;
		$page     = max( 1, (int) ( $filters['page'] ?? 1 ) );

		$where = array( "r.prize_type IN ('physical','virtual')" );
		$args  = array();

		$type = (string) ( $filters['type'] ?? '' );
		if ( in_array( $type, array( 'physical', 'virtual' ), true ) ) {
			$where[] = 'r.prize_type=%s';
			$args[]  = $type;
		}

		$status = (string) ( $filters['status'] ?? '' );
		if ( 'open' === $status ) {
			$where[] = "r.award_status IN ('pending_claim','manual_pending','claim_submitted','shipped')";
		} elseif ( in_array( $status, self::STATUSES, true ) ) {
			$where[] = 'r.award_status=%s';
			$args[]  = $status;
		}

		$bounds = $this->bounds( (string) ( $filters['range'] ?? 'all' ), (string) ( $filters['start'] ?? '' ), (string) ( $filters['end'] ?? '' ) );
		if ( null !== $bounds[0] ) {
			$where[] = 'r.created_at>=%s';
			$args[]  = $bounds[0];
		}
		if ( null !== $bounds[1] ) {
			$where[] = 'r.created_at<%s';
			$args[]  = $bounds[1];
		}

		$keyword = trim( (string) ( $filters['keyword'] ?? '' ) );
		if ( '' !== $keyword ) {
			$where[] = '(r.prize_name LIKE %s OR r.request_uuid LIKE %s)';
			$args[]  = '%' . $keyword . '%';
			$args[]  = $keyword . '%';
		}

		$where_sql = implode( ' AND ', $where );
		$users     = (string) $this->deps['users_table'];

		// 没有筛选条件时 SQL 里没有占位符，直接执行；带着空参数调 prepare()
		// 会触发 WP 6.2+ 的「必须包含占位符」告警（Query Monitor 会记一条）。
		$count_sql = "SELECT COUNT(*) AS total FROM {$requests} r WHERE {$where_sql}";
		$row       = $this->deps['db']->get_row(
			$args ? $this->deps['db']->prepare( $count_sql, ...$args ) : $count_sql
		);
		$total   = (int) ( $row->total ?? 0 );
		$pages   = $total > 0 ? (int) ceil( $total / $per_page ) : 0;
		$page    = $pages > 0 ? min( $page, $pages ) : 1;
		$offset  = ( $page - 1 ) * $per_page;

		$rows = $this->deps['db']->get_results(
			$this->deps['db']->prepare(
				"SELECT r.id,r.request_uuid,r.user_id,r.game,r.prize_name,r.prize_type,r.prize_value,r.award_status,r.fulfillment_status,r.created_at,r.updated_at,
					c.claim_status,c.submitted_at,c.tracking_data,
					u.display_name
				FROM {$requests} r
				LEFT JOIN {$claims} c ON c.request_id=r.id
				LEFT JOIN {$users} u ON u.ID=r.user_id
				WHERE {$where_sql}
				ORDER BY r.id DESC
				LIMIT %d OFFSET %d",
				...array_merge( $args, array( $per_page, $offset ) )
			)
		);

		$items = array();
		foreach ( (array) $rows as $item ) {
			$items[] = self::row( $item );
		}

		return array(
			'items'    => $items,
			'total'    => $total,
			'pages'    => $pages,
			'page'     => $page,
			'per_page' => $per_page,
			'stats'    => $this->stats(),
			'filters'  => $filters,
		);
	}

	/**
	 * Queue counters, always global so the tiles stay stable while filtering.
	 *
	 * @return array<string,int>
	 */
	public function stats(): array {
		$requests = $this->deps['schema']->table( 'requests' );
		$claims   = $this->deps['schema']->table( 'claims' );
		$today    = $this->today_start();

		$row = $this->deps['db']->get_row(
			$this->deps['db']->prepare(
				"SELECT
					COALESCE(SUM(CASE WHEN r.award_status='claim_submitted' AND r.prize_type='physical' THEN 1 ELSE 0 END),0) AS pending_ship,
					COALESCE(SUM(CASE WHEN r.award_status='claim_submitted' AND r.prize_type='virtual' THEN 1 ELSE 0 END),0) AS pending_deliver,
					COALESCE(SUM(CASE WHEN r.award_status='shipped' THEN 1 ELSE 0 END),0) AS shipped,
					COALESCE(SUM(CASE WHEN r.award_status IN ('pending_claim','manual_pending') THEN 1 ELSE 0 END),0) AS awaiting_user,
					COALESCE(SUM(CASE WHEN r.award_status='fulfilled' THEN 1 ELSE 0 END),0) AS fulfilled,
					COALESCE(SUM(CASE WHEN r.award_status='shipped' AND c.updated_at>=%s THEN 1 ELSE 0 END),0) AS today_shipped,
					COALESCE(SUM(CASE WHEN r.award_status='cancelled' THEN 1 ELSE 0 END),0) AS cancelled
				FROM {$requests} r
				LEFT JOIN {$claims} c ON c.request_id=r.id
				WHERE r.prize_type IN ('physical','virtual')",
				$today
			)
		);

		return array(
			'pending_ship'    => (int) ( $row->pending_ship ?? 0 ),
			'pending_deliver' => (int) ( $row->pending_deliver ?? 0 ),
			'shipped'         => (int) ( $row->shipped ?? 0 ),
			'awaiting_user'   => (int) ( $row->awaiting_user ?? 0 ),
			'fulfilled'       => (int) ( $row->fulfilled ?? 0 ),
			'today_shipped'   => (int) ( $row->today_shipped ?? 0 ),
			'cancelled'       => (int) ( $row->cancelled ?? 0 ),
		);
	}

	/**
	 * One queue item with the winner's claim decrypted.
	 *
	 * @param int $id Request ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function detail( int $id ) {
		$request = $this->request_row( $id );
		if ( is_wp_error( $request ) ) {
			return $request;
		}

		$claim = $this->claim_row( $id );
		$data  = $claim ? $this->decrypted( $claim, $request ) : array();
		$type  = (string) $request->prize_type;
		$state = (string) $request->award_status;

		$fields = array();
		if ( 'virtual' === $type ) {
			if ( '' !== (string) ( $data['account'] ?? '' ) ) {
				$fields[] = array( 'key' => 'account', 'label' => __( '接收账号', 'sakura-imgopt' ), 'value' => (string) $data['account'] );
			}
			if ( '' !== (string) ( $data['note'] ?? '' ) ) {
				$fields[] = array( 'key' => 'note', 'label' => __( '补充说明', 'sakura-imgopt' ), 'value' => (string) $data['note'] );
			}
		} else {
			if ( '' !== (string) ( $data['name'] ?? '' ) ) {
				$fields[] = array( 'key' => 'name', 'label' => __( '收件人', 'sakura-imgopt' ), 'value' => (string) $data['name'] );
			}
			if ( '' !== (string) ( $data['phone'] ?? '' ) ) {
				$fields[] = array( 'key' => 'phone', 'label' => __( '联系电话', 'sakura-imgopt' ), 'value' => (string) $data['phone'] );
			}
			if ( '' !== (string) ( $data['address'] ?? '' ) ) {
				$fields[] = array( 'key' => 'address', 'label' => __( '详细收货地址', 'sakura-imgopt' ), 'value' => (string) $data['address'] );
			}
		}

		return array(
			'id'          => (int) $request->id,
			'uuid'        => (string) $request->request_uuid,
			'user_id'     => (int) $request->user_id,
			'user_name'   => $this->user_name( $request ),
			'prize_name'  => (string) $request->prize_name,
			'prize_type'  => $type,
			'type_label'  => 'virtual' === $type ? __( '虚拟', 'sakura-imgopt' ) : __( '实物', 'sakura-imgopt' ),
			'status'      => $state,
			'status_label' => self::status_label( $type, $state ),
			'created_at'  => $this->stamp( (string) $request->created_at ),
			'game'        => (string) $request->game,
			'claim'       => array(
				'submitted' => (bool) $claim,
				'at'        => $claim ? $this->stamp( (string) $claim->submitted_at ) : '',
				'fields'    => $fields,
				'copy'      => $this->copy_text( $fields ),
				'error'     => $claim && ! $fields ? __( '领取信息无法解密，请联系用户重新提交。', 'sakura-imgopt' ) : '',
			),
			'tracking'    => $this->tracking( (string) ( $claim->tracking_data ?? '' ), true ),
			'delivery'    => self::delivery_label( (string) ( json_decode( (string) ( $claim->tracking_data ?? '' ), true )['mode'] ?? '' ) ),
			'actions'     => self::actions( $type, $state, (bool) $claim ),
			'waiting'     => self::waiting( $state ),
		);
	}

	/**
	 * Record a carrier and tracking number, then mark the request shipped.
	 *
	 * @param int                 $id     Request ID.
	 * @param array<string,mixed> $input  company_code/company_name/number/note.
	 * @param int                 $actor  Acting user.
	 * @return array<string,mixed>|WP_Error
	 */
	public function ship( int $id, array $input, int $actor ) {
		$request = $this->request_row( $id );
		if ( is_wp_error( $request ) ) {
			return $request;
		}
		if ( 'physical' !== (string) $request->prize_type ) {
			return new WP_Error( 'fulfillment_type_invalid', __( '只有实物奖品需要填写物流信息。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}
		if ( 'claim_submitted' !== (string) $request->award_status ) {
			return new WP_Error( 'fulfillment_status_invalid', __( '该记录当前状态不可发货。', 'sakura-imgopt' ), array( 'status' => 409 ) );
		}

		$company = trim( wp_strip_all_tags( (string) ( $input['company_name'] ?? '' ) ) );
		$number  = preg_replace( '/\s+/', '', (string) ( $input['number'] ?? '' ) ) ?? '';
		if ( '' === $company || '' === $number ) {
			return new WP_Error( 'tracking_required', __( '请选择快递公司并填写运单号。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		$result = $this->deps['records']->update(
			$id,
			array(
				'status'   => 'shipped',
				'tracking' => array(
					'company_code' => (string) ( $input['company_code'] ?? '' ),
					'company_name' => $company,
					'number'       => $number,
					'note'         => (string) ( $input['note'] ?? '' ),
				),
			),
			$actor
		);

		return is_wp_error( $result ) ? $result : $this->detail( $id );
	}

	/**
	 * Hand a virtual prize over and close the record.
	 *
	 * @param int                 $id     Request ID.
	 * @param array<string,mixed> $input  content/note.
	 * @param int                 $actor  Acting user.
	 * @return array<string,mixed>|WP_Error
	 */
	public function deliver( int $id, array $input, int $actor ) {
		$request = $this->request_row( $id );
		if ( is_wp_error( $request ) ) {
			return $request;
		}
		if ( 'virtual' !== (string) $request->prize_type ) {
			return new WP_Error( 'fulfillment_type_invalid', __( '实物奖品请使用发货填写物流信息。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}
		if ( ! in_array( (string) $request->award_status, array( 'claim_submitted', 'manual_pending' ), true ) ) {
			return new WP_Error( 'fulfillment_status_invalid', __( '该记录当前状态不可发放。', 'sakura-imgopt' ), array( 'status' => 409 ) );
		}

		// 虚拟奖品的两种真实发放方式：给兑换码，或在对方账号上代充。
		// 代充往往没有「内容」可贴，只留一句到账说明，所以只要求两者之一。
		$mode    = sanitize_key( (string) ( $input['mode'] ?? 'recharge' ) );
		$mode    = in_array( $mode, array( 'code', 'recharge', 'note' ), true ) ? $mode : 'recharge';
		$content = mb_substr( trim( wp_strip_all_tags( (string) ( $input['content'] ?? '' ) ) ), 0, 500 );
		$note    = mb_substr( trim( wp_strip_all_tags( (string) ( $input['note'] ?? '' ) ) ), 0, 200 );

		if ( '' === $content ) {
			return new WP_Error(
				'delivery_required',
				'code' === $mode ? __( '请填写兑换码。', 'sakura-imgopt' ) : ( 'recharge' === $mode ? __( '请填写到账说明。', 'sakura-imgopt' ) : __( '请填写发放说明。', 'sakura-imgopt' ) ),
				array( 'status' => 400 )
			);
		}

		$proof_id = (int) ( $input['proof_id'] ?? 0 );
		if ( $proof_id > 0 && ! $this->is_proof( $proof_id ) ) {
			return new WP_Error( 'proof_invalid', __( '凭证图片无效，请重新上传。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		$previous = $this->claim_row( $id );
		$old      = self::tracking_from_json( (string) ( $previous->tracking_data ?? '' ) );

		$now  = (string) $this->deps['clock']->now();
		$ok   = $this->deps['claims']->save_tracking(
			$id,
			(int) $request->user_id,
			array(
				'kind'       => 'virtual',
				'mode'       => $mode,
				'content'    => $content,
				'note'       => $note,
				'proof_id'   => $proof_id,
				'shipped_at' => $now,
				'shipped_by' => $actor,
			),
			$now
		);
		if ( ! $ok ) {
			return new WP_Error( 'fulfillment_save_failed', __( '无法保存发放信息。', 'sakura-imgopt' ), array( 'status' => 500 ) );
		}

		$result = $this->deps['records']->update( $id, array( 'status' => 'fulfilled' ), $actor );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$old_proof = (int) ( $old['proof_id'] ?? 0 );
		if ( $old_proof > 0 && $old_proof !== $proof_id ) {
			/*
			 * 换图后旧凭证要真的删掉，否则凭证图会在媒体库里越攒越多。
			 * 文件空间的删除守卫默认拦住普通 delete_attachment，这里只对
			 * 刚刚被替换的那一张放行（与删除执行器用的是同一个过滤器）。
			 */
			$allow = static function ( $allowed, $post_id ) use ( $old_proof ) {
				return (int) $post_id === $old_proof ? true : $allowed;
			};

			add_filter( 'sufm_allow_attachment_delete', $allow, 10, 2 );
			wp_delete_attachment( $old_proof, true );
			remove_filter( 'sufm_allow_attachment_delete', $allow, 10 );
		}

		$this->notify_virtual( $request, $mode, $content, $note );

		return $this->detail( $id );
	}

	/**
	 * Mark a shipped parcel as received.
	 *
	 * @param int $id    Request ID.
	 * @param int $actor Acting user.
	 * @return array<string,mixed>|WP_Error
	 */
	public function complete( int $id, int $actor ) {
		$request = $this->request_row( $id );
		if ( is_wp_error( $request ) ) {
			return $request;
		}
		if ( 'shipped' !== (string) $request->award_status ) {
			return new WP_Error( 'fulfillment_status_invalid', __( '该记录当前状态不可确认签收。', 'sakura-imgopt' ), array( 'status' => 409 ) );
		}

		$result = $this->deps['records']->update( $id, array( 'status' => 'fulfilled' ), $actor );

		return is_wp_error( $result ) ? $result : $this->detail( $id );
	}

	/**
	 * Close a queue item without fulfilling it.
	 *
	 * @param int $id    Request ID.
	 * @param int $actor Acting user.
	 * @return array<string,mixed>|WP_Error
	 */
	public function cancel( int $id, int $actor ) {
		$request = $this->request_row( $id );
		if ( is_wp_error( $request ) ) {
			return $request;
		}
		if ( ! in_array( (string) $request->award_status, self::OPEN_STATUSES, true ) ) {
			return new WP_Error( 'fulfillment_status_invalid', __( '该记录当前状态不可取消。', 'sakura-imgopt' ), array( 'status' => 409 ) );
		}

		$result = $this->deps['records']->update( $id, array( 'status' => 'cancelled' ), $actor );

		return is_wp_error( $result ) ? $result : $this->detail( $id );
	}

	/**
	 * Shape one queue row.
	 *
	 * @param object $row Joined row.
	 * @return array<string,mixed>
	 */
	private static function row( object $row ): array {
		$type   = sanitize_key( (string) ( $row->prize_type ?? '' ) );
		$status = sanitize_key( (string) ( $row->award_status ?? '' ) );
		$claim  = 'submitted' === (string) ( $row->claim_status ?? '' );
		$name   = trim( (string) ( $row->display_name ?? '' ) );

		return array(
			'id'           => (int) ( $row->id ?? 0 ),
			'uuid'         => (string) ( $row->request_uuid ?? '' ),
			'user_id'      => (int) ( $row->user_id ?? 0 ),
			'user_name'    => '' !== $name ? $name : '#' . (int) ( $row->user_id ?? 0 ),
			'game'         => (string) ( $row->game ?? '' ),
			'prize_name'   => (string) ( $row->prize_name ?? '' ),
			'prize_type'   => $type,
			'type_label'   => 'virtual' === $type ? __( '虚拟', 'sakura-imgopt' ) : __( '实物', 'sakura-imgopt' ),
			'status'       => $status,
			'status_label' => self::status_label( $type, $status ),
			'status_tone'  => self::status_tone( $status ),
			'has_claim'    => $claim,
			'claim_at'     => $claim && ! empty( $row->submitted_at ) ? (string) mysql2date( 'm-d H:i', (string) $row->submitted_at ) : '',
			'created_at'   => ! empty( $row->created_at ) ? (string) mysql2date( 'm-d H:i', (string) $row->created_at ) : '',
			'tracking'     => self::tracking_from_json( (string) ( $row->tracking_data ?? '' ) ),
			'actions'      => self::actions( $type, $status, $claim ),
			'waiting'      => self::waiting( $status ),
		);
	}

	/**
	 * Status copy for one prize type.
	 *
	 * @param string $type   Prize type.
	 * @param string $status Award status.
	 * @return string
	 */
	public static function status_label( string $type, string $status ): string {
		$labels = array(
			'pending_claim'   => __( '待用户领取', 'sakura-imgopt' ),
			'manual_pending'  => __( '待用户提交', 'sakura-imgopt' ),
			'claim_submitted' => 'virtual' === $type ? __( '待发放', 'sakura-imgopt' ) : __( '待发货', 'sakura-imgopt' ),
			'shipped'         => __( '已发货', 'sakura-imgopt' ),
			'fulfilled'       => __( '已完成', 'sakura-imgopt' ),
			'cancelled'       => __( '已取消', 'sakura-imgopt' ),
		);

		return (string) ( $labels[ $status ] ?? __( '已记录', 'sakura-imgopt' ) );
	}

	/**
	 * Status tone.
	 *
	 * @param string $status Award status.
	 * @return string success|warning|danger|neutral
	 */
	public static function status_tone( string $status ): string {
		if ( in_array( $status, array( 'claim_submitted', 'shipped', 'pending_claim', 'manual_pending' ), true ) ) {
			return 'warning';
		}
		if ( 'fulfilled' === $status ) {
			return 'success';
		}
		if ( 'cancelled' === $status ) {
			return 'danger';
		}

		return 'neutral';
	}

	/**
	 * Copy for one virtual delivery mode.
	 *
	 * @param string $mode code|recharge|note|''.
	 * @return string
	 */
	public static function delivery_label( string $mode ): string {
		$labels = array(
			'code'     => __( '兑换码', 'sakura-imgopt' ),
			'recharge' => __( '代充', 'sakura-imgopt' ),
			'note'     => __( '发放说明', 'sakura-imgopt' ),
		);

		return (string) ( $labels[ $mode ] ?? '' );
	}

	/**
	 * Who the row is waiting on.
	 *
	 * @param string $status Award status.
	 * @return string user|admin|transit|done|closed
	 */
	public static function waiting( string $status ): string {
		if ( in_array( $status, array( 'pending_claim', 'manual_pending' ), true ) ) {
			return 'user';
		}
		if ( 'claim_submitted' === $status ) {
			return 'admin';
		}
		if ( 'shipped' === $status ) {
			return 'transit';
		}
		if ( 'fulfilled' === $status ) {
			return 'done';
		}

		return 'closed';
	}

	/**
	 * Which buttons the row gets. Decided on the server so the queue cannot offer
	 * an action the state machine will reject.
	 *
	 * @param string $type      Prize type.
	 * @param string $status    Award status.
	 * @param bool   $has_claim Whether a claim row exists.
	 * @return array<int,string>
	 */
	public static function actions( string $type, string $status, bool $has_claim ): array {
		$actions = array();

		// No claim, no hand-over: a row whose claim row went missing shows only
		// "cancel" instead of inviting an operator to ship blind.
		if ( $has_claim ) {
			$actions[] = 'detail';
		} elseif ( in_array( $status, array( 'shipped', 'fulfilled' ), true ) ) {
			$actions[] = 'detail';
		}
		if ( $has_claim && 'claim_submitted' === $status ) {
			$actions[] = 'physical' === $type ? 'ship' : 'deliver';
		}
		if ( 'shipped' === $status ) {
			$actions[] = 'complete';
		}
		if ( in_array( $status, self::OPEN_STATUSES, true ) ) {
			$actions[] = 'cancel';
		}

		return $actions;
	}

	/**
	 * One request row.
	 *
	 * @param int $id Request ID.
	 * @return object|WP_Error
	 */
	private function request_row( int $id ) {
		$requests = $this->deps['schema']->table( 'requests' );
		$users    = (string) $this->deps['users_table'];
		$row      = $this->deps['db']->get_row(
			$this->deps['db']->prepare(
				"SELECT r.*, u.display_name FROM {$requests} r LEFT JOIN {$users} u ON u.ID=r.user_id WHERE r.id=%d",
				$id
			)
		);

		if ( ! $row || ! in_array( (string) $row->prize_type, array( 'physical', 'virtual' ), true ) ) {
			return new WP_Error( 'fulfillment_not_found', __( '待发放记录不存在。', 'sakura-imgopt' ), array( 'status' => 404 ) );
		}

		return $row;
	}

	/**
	 * Claim row of one request.
	 *
	 * @param int $id Request ID.
	 * @return object|null
	 */
	private function claim_row( int $id ): ?object {
		$claims = $this->deps['schema']->table( 'claims' );

		return $this->deps['db']->get_row(
			$this->deps['db']->prepare( "SELECT * FROM {$claims} WHERE request_id=%d LIMIT 1", $id )
		);
	}

	/**
	 * Decrypt a claim row.
	 *
	 * @param object $claim   Claim row.
	 * @param object $request Request row.
	 * @return array<string,mixed>
	 */
	private function decrypted( object $claim, object $request ): array {
		$data = $this->deps['claims']->decrypt( (string) $claim->claim_data, (int) $request->id, (int) $request->user_id );

		return is_wp_error( $data ) ? array() : (array) $data;
	}

	/**
	 * Tracking blob as a typed array.
	 *
	 * @param string $json     Stored JSON.
	 * @param bool   $with_url Resolve the proof attachment to image URLs.
	 * @return array<string,mixed>
	 */
	private function tracking( string $json, bool $with_url = false ): array {
		$tracking = self::tracking_from_json( $json );

		if ( $with_url ) {
			$tracking['proof'] = $this->proof_url( (int) $tracking['proof_id'] );
		}

		return $tracking;
	}

	/**
	 * Resolve one proof attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return array{url:string,thumb:string}
	 */
	private function proof_url( int $id ): array {
		if ( $id < 1 || 'attachment' !== get_post_type( $id ) ) {
			return array( 'url' => '', 'thumb' => '' );
		}

		return array(
			'url'   => (string) wp_get_attachment_image_url( $id, 'full' ),
			'thumb' => (string) wp_get_attachment_image_url( $id, 'thumbnail' ),
		);
	}

	/**
	 * Whether an attachment ID is an uploaded image.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	private function is_proof( int $id ): bool {
		return 'attachment' === get_post_type( $id ) && wp_attachment_is_image( $id );
	}

	/**
	 * Decode the tracking blob.
	 *
	 * @param string $json Stored JSON.
	 * @return array<string,mixed>
	 */
	private static function tracking_from_json( string $json ): array {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return array();
		}

		return array(
			'kind'         => (string) ( $data['kind'] ?? 'express' ),
			'mode'         => (string) ( $data['mode'] ?? '' ),
			'company_code' => (string) ( $data['company_code'] ?? '' ),
			'company_name' => (string) ( $data['company_name'] ?? '' ),
			'number'       => (string) ( $data['number'] ?? '' ),
			'content'      => (string) ( $data['content'] ?? '' ),
			'note'         => (string) ( $data['note'] ?? '' ),
			'proof_id'     => (int) ( $data['proof_id'] ?? 0 ),
			'shipped_at'   => (string) ( $data['shipped_at'] ?? '' ),
		);
	}

	/**
	 * One text block for the copy button.
	 *
	 * @param array<int,array{label:string,value:string}> $fields Claim fields.
	 * @return string
	 */
	private function copy_text( array $fields ): string {
		$lines = array();
		foreach ( $fields as $field ) {
			$lines[] = $field['label'] . '：' . $field['value'];
		}

		return implode( "\n", $lines );
	}

	/**
	 * Winner name for a request.
	 *
	 * @param object $request Request row.
	 * @return string
	 */
	private function user_name( object $request ): string {
		$name = trim( (string) ( $request->display_name ?? '' ) );

		return '' !== $name ? $name : '#' . (int) $request->user_id;
	}

	/**
	 * Format a datetime for the queue.
	 *
	 * @param string $stamp Stored datetime.
	 * @return string
	 */
	private function stamp( string $stamp ): string {
		return '' !== $stamp ? (string) mysql2date( 'm-d H:i', $stamp ) : '';
	}

	/**
	 * Start of today in the site's timezone.
	 *
	 * @return string
	 */
	private function today_start(): string {
		return (string) $this->deps['clock']->today() . ' 00:00:00';
	}

	/**
	 * Date window for a range id.
	 *
	 * @param string $range today|7d|30d|all.
	 * @param string $start Custom start (Y-m-d or datetime).
	 * @param string $end   Custom end.
	 * @return array{0:string|null,1:string|null}
	 */
	private function bounds( string $range, string $start, string $end ): array {
		$today = (string) $this->deps['clock']->today();

		if ( 'custom' === $range ) {
			$from = '' !== $start ? $this->normalize_bound( $start, false ) : null;
			$to   = '' !== $end ? $this->normalize_bound( $end, true ) : null;

			return array( $from, $to );
		}

		$days = array( 'today' => 0, '7d' => 6, '30d' => 29 );

		if ( isset( $days[ $range ] ) ) {
			$from = (string) gmdate( 'Y-m-d', strtotime( $today . ' -' . $days[ $range ] . ' days' ) );

			return array( $from . ' 00:00:00', null );
		}

		return array( null, null );
	}

	/**
	 * Normalise one custom bound.
	 *
	 * @param string $value Value.
	 * @param bool   $end   Inclusive end.
	 * @return string|null
	 */
	private function normalize_bound( string $value, bool $end ): ?string {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return $value . ( $end ? ' 23:59:59' : ' 00:00:00' );
		}

		return $value;
	}

	/**
	 * Tell the winner a virtual prize has been handed over.
	 *
	 * @param object $request Request row.
	 * @param string $content Delivery content.
	 * @param string $note    Delivery note.
	 * @return void
	 */
	private function notify_virtual( object $request, string $mode, string $content, string $note ): void {
		$user_id = (int) $request->user_id;
		$lines   = array(
			'recharge' === $mode
				? __( '你好，你抽中的虚拟奖品已完成代充。', 'sakura-imgopt' )
				: __( '你好，你抽中的虚拟奖品已发放。', 'sakura-imgopt' ),
		);

		$lines[] = sprintf(
			/* translators: %s: prize name. */
			__( '奖品：%s', 'sakura-imgopt' ),
			esc_html( (string) $request->prize_name )
		);
		if ( '' !== $content ) {
			$lines[] = sprintf(
				/* translators: %s: delivery content. */
				'code' === $mode ? __( '兑换码：%s', 'sakura-imgopt' ) : __( '发放内容：%s', 'sakura-imgopt' ),
				esc_html( $content )
			);
		}
		if ( '' !== $note ) {
			$lines[] = sprintf(
				/* translators: %s: delivery note. */
				__( '备注：%s', 'sakura-imgopt' ),
				esc_html( $note )
			);
		}

		$url     = function_exists( 'zib_get_user_center_url' ) ? (string) zib_get_user_center_url( 'lottery' ) : ( \Sakura\ImageOptimizer\Zibll\Lottery\Frontend\Page::entry_url() ?: home_url( '/lucky/' ) );
		$lines[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( '查看我的抽奖中心', 'sakura-imgopt' ) . '</a>';

		Theme_Message::send( $user_id, __( '你的虚拟奖品已发放', 'sakura-imgopt' ), implode( '<br>', $lines ) );
	}
}
