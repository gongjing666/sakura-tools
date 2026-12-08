<?php
/**
 * Draw request reads and writes.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Repositories;

use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * SQL for the requests table only.
 */
final class Requests {

	/**
	 * A settled win, shared by the user-center counters and filters.
	 */
	private const WIN_STATUSES = array( 'awarded', 'card_ready', 'coupon_pending', 'coupon_ready', 'pending_claim', 'manual_pending', 'claim_submitted', 'shipped', 'fulfilled' );

	/**
	 * Non-automatic prizes, used by the "高价值" filter.
	 */
	private const HIGH_VALUE_SQL = "'zib_card_pass','coupon','physical','virtual'";

	/**
	 * Prize types exposed by the user-center filters.
	 */
	private const FILTER_TYPES = array( 'points', 'balance', 'zib_card_pass', 'coupon', 'physical', 'virtual' );

	/**
	 * SQL list for the settled-win statuses.
	 *
	 * @return string
	 */
	private static function win_status_sql(): string {
		return "'" . implode( "','", self::WIN_STATUSES ) . "'";
	}

	/**
	 * Database contract.
	 *
	 * @var Db
	 */
	private Db $db;

	/**
	 * Table gateway.
	 *
	 * @var Schema
	 */
	private Schema $schema;

	/**
	 * Store dependencies only.
	 *
	 * @param Db     $db     Database contract.
	 * @param Schema $schema Table gateway.
	 */
	public function __construct( Db $db, Schema $schema ) {
		$this->db     = $db;
		$this->schema = $schema;
	}

	/**
	 * Insert one request row.
	 *
	 * @param array<string,mixed> $row    Column values.
	 * @param array<int,string>   $format Format specifiers.
	 * @return int|false
	 */
	public function insert( array $row, array $format = array() ) {
		return $this->db->insert( $this->schema->table( 'requests' ), $row, $format );
	}

	/**
	 * One request by UUID.
	 *
	 * @param string $uuid Request UUID.
	 * @return object|null
	 */
	public function find_by_uuid( string $uuid ): ?object {
		$table = $this->schema->table( 'requests' );

		return $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE request_uuid=%s", $uuid ) );
	}

	/**
	 * One request by ID.
	 *
	 * @param int $id Request ID.
	 * @return object|null
	 */
	public function find_by_id( int $id ): ?object {
		$table = $this->schema->table( 'requests' );

		return $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE id=%d", $id ) );
	}

	/**
	 * Update one request row.
	 *
	 * @param int                 $id     Request ID.
	 * @param array<string,mixed> $data   Columns.
	 * @param array<int,string>   $format Formats.
	 * @return bool
	 */
	public function update( int $id, array $data, array $format = array() ): bool {
		$updated = $this->db->update(
			$this->schema->table( 'requests' ),
			$data,
			array( 'id' => $id ),
			$format,
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Apply the grant worker's waiting-state fields without overwriting a
	 * request that the winner or an admin already advanced.
	 *
	 * The worker runs hourly and may arrive after the user submitted a claim or
	 * after an admin shipped/delivered the prize. The status predicate is the
	 * guard: a 0-row result means the row is no longer waiting and must be left
	 * untouched.
	 *
	 * @param int    $id                 Request ID.
	 * @param string $expected_status    pending_claim|manual_pending.
	 * @param string $award_status       Target award status.
	 * @param string $fulfillment_status Target fulfillment status.
	 * @param string $now                Now.
	 * @return bool True only when this call actually changed the waiting row.
	 */
	public function advance_from_grant( int $id, string $expected_status, string $award_status, string $fulfillment_status, string $now ): bool {
		$table = $this->schema->table( 'requests' );
		$rows  = $this->db->query(
			$this->db->prepare(
				"UPDATE {$table} SET award_status=%s,fulfillment_status=%s,updated_at=%s WHERE id=%d AND request_status='settled' AND award_status=%s",
				$award_status,
				$fulfillment_status,
				$now,
				$id,
				$expected_status
			)
		);

		return 1 === $rows;
	}

	/**
	 * Count winning requests for one user inside a window.
	 *
	 * @param int    $user_id User ID.
	 * @param string $from    Inclusive start datetime.
	 * @param string $to      Exclusive end datetime.
	 * @return int
	 */
	public function count_wins_between( int $user_id, string $from, string $to ): int {
		$table = $this->schema->table( 'requests' );
		$sql   = "SELECT COUNT(*) FROM {$table} WHERE user_id=%d AND created_at>=%s AND created_at<%s AND prize_type<>'none' AND award_status IN (" . self::win_status_sql() . ')';

		return (int) $this->db->get_var( $this->db->prepare( $sql, $user_id, $from, $to ) );
	}

	/**
	 * Mark an admitted request as terminally failed without charge.
	 *
	 * @param string $uuid    Request UUID.
	 * @param string $message Safe public error.
	 * @return bool
	 */
	public function fail( string $uuid, string $message ): bool {
		$table = $this->schema->table( 'requests' );
		$rows  = $this->db->query(
			$this->db->prepare(
				"UPDATE {$table} SET request_status='failed_no_charge',fulfillment_status='none',award_status='failed',cost_status='none',error_message=%s,updated_at=%s WHERE request_uuid=%s AND request_status='admitted'",
				mb_substr( wp_strip_all_tags( $message ), 0, 255 ),
				current_time( 'mysql' ),
				$uuid
			)
		);

		return false !== $rows;
	}

	/**
	 * Mark one admitted request failed only if it is still mid-settlement.
	 *
	 * Recovery used to overwrite by id unconditionally; an online settle that
	 * committed first could then be flipped to failed. The status predicate is
	 * the guard, and a 1-row result tells recovery whether it actually changed
	 * anything.
	 *
	 * @param int    $id      Request ID.
	 * @param string $message Safe error.
	 * @param string $now     Now.
	 * @return bool True only when this call changed the row.
	 */
	public function fail_admitted( int $id, string $message, string $now ): bool {
		$table = $this->schema->table( 'requests' );
		$rows  = $this->db->query(
			$this->db->prepare(
				"UPDATE {$table} SET request_status='failed_no_charge',fulfillment_status='none',award_status='failed',cost_status='none',error_message=%s,settled_at=%s,updated_at=%s WHERE id=%d AND request_status='admitted' AND award_status='processing'",
				mb_substr( wp_strip_all_tags( $message ), 0, 255 ),
				$now,
				$now,
				$id
			)
		);

		return 1 === $rows;
	}

	/**
	 * Locking read of one request by UUID.
	 *
	 * @param string $uuid Request UUID.
	 * @return object|null
	 */
	public function find_by_uuid_for_update( string $uuid ): ?object {
		$table = $this->schema->table( 'requests' );

		return $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE request_uuid=%s FOR UPDATE", $uuid ) );
	}

	/**
	 * Serialize draws for one user through the states draw_lock row.
	 *
	 * @param int    $user_id User ID.
	 * @param string $now     Now.
	 * @return bool
	 */
	public function lock_user_draw( int $user_id, string $now ): bool {
		$table = $this->schema->table( 'states' );
		$saved = $this->db->query(
			$this->db->prepare(
				"INSERT INTO {$table} (user_id,game,state_data,updated_at) VALUES (%d,'draw_lock','',%s) ON DUPLICATE KEY UPDATE updated_at=VALUES(updated_at)",
				$user_id,
				$now
			)
		);
		if ( false === $saved ) {
			return false;
		}

		$id = $this->db->get_var( $this->db->prepare( "SELECT id FROM {$table} WHERE user_id=%d AND game='draw_lock' FOR UPDATE", $user_id ) );

		return ! empty( $id );
	}

	/**
	 * Locking read by primary key.
	 *
	 * @param int $id Request ID.
	 * @return object|null
	 */
	public function find_by_id_for_update( int $id ): ?object {
		$table = $this->schema->table( 'requests' );

		return $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE id=%d FOR UPDATE", $id ) );
	}

	/**
	 * Won counts per pool item for one user.
	 *
	 * @param int            $user_id  User ID.
	 * @param array<int,int> $item_ids Pool item IDs.
	 * @return array<int,int>
	 */
	public function won_counts( int $user_id, array $item_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $item_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}

		$table        = $this->schema->table( 'requests' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $this->db->get_results(
			$this->db->prepare(
				"SELECT pool_item_id,COUNT(*) AS won_count FROM {$table} WHERE user_id=%d AND pool_item_id IN ({$placeholders}) AND award_status IN ('awarded','card_ready','coupon_pending','coupon_ready','pending_claim','manual_pending','claim_submitted','fulfilled') GROUP BY pool_item_id",
				...array_merge( array( $user_id ), $ids )
			)
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row->pool_item_id ] = (int) $row->won_count;
		}

		return $out;
	}
	/**
	 * Recent requests for one user (front records).
	 *
	 * @param int $user_id  User ID.
	 * @param int $page     Page.
	 * @param int $per_page Page size.
	 * @return array{items:array<int,object>,total:int}
	 */
	public function recent_for_user( int $user_id, int $page = 1, int $per_page = 20 ): array {
		$table = $this->schema->table( 'requests' );
		$items = $this->db->get_results(
			$this->db->prepare(
				"SELECT id,request_uuid,game,prize_name,prize_type,prize_value,cost_type,cost_amount,award_status,fulfillment_status,created_at FROM {$table} WHERE user_id=%d AND award_status NOT IN ('processing','failed') ORDER BY created_at DESC,id DESC LIMIT %d OFFSET %d",
				$user_id,
				$per_page,
				( $page - 1 ) * $per_page
			)
		);

		// The lottery records box asks for the newest four rows on every page view
		// and only needs the total to decide whether to show "view all". A short
		// first page is the whole list, so the COUNT(*) query would be redundant.
		if ( 1 === $page && $per_page > 0 && count( $items ) < $per_page ) {
			return array( 'items' => $items, 'total' => count( $items ) );
		}

		$total = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id=%d AND award_status NOT IN ('processing','failed')", $user_id ) );

		return array( 'items' => $items, 'total' => $total );
	}

	/**
	 * Counters and type counts in one grouped query.
	 *
	 * The user-center counters, filter chips and "高价值" spotlight all come
	 * from this single scan so they can never disagree with the lists. It also
	 * replaces the previous two aggregate queries during first paint.
	 *
	 * @param int $user_id User ID.
	 * @return array{draws:int,wins:int,pending:int,types:array<string,int>}
	 */
	public function user_record_summary( int $user_id ): array {
		$table = $this->schema->table( 'requests' );
		$sql   = "SELECT prize_type,award_status,COUNT(*) AS c FROM {$table} WHERE user_id=%d AND award_status NOT IN ('processing','failed') GROUP BY prize_type,award_status";
		$rows  = $this->db->get_results( $this->db->prepare( $sql, $user_id ) );
		$types = array_fill_keys( self::FILTER_TYPES, 0 );
		$draws = 0;
		$wins  = 0;
		$pending = 0;

		foreach ( $rows as $row ) {
			$type   = sanitize_key( (string) ( $row->prize_type ?? '' ) );
			$status = sanitize_key( (string) ( $row->award_status ?? '' ) );
			$count  = (int) ( $row->c ?? 0 );

			$draws += $count;

			if ( 'none' !== $type && in_array( $status, self::WIN_STATUSES, true ) ) {
				$wins += $count;

				if ( isset( $types[ $type ] ) ) {
					$types[ $type ] += $count;
				}
			}

			if ( ( 'physical' === $type && 'pending_claim' === $status ) || ( 'virtual' === $type && 'manual_pending' === $status ) ) {
				$pending += $count;
			}
		}

		return array(
			'draws'   => $draws,
			'wins'    => $wins,
			'pending' => $pending,
			'types'   => $types,
		);
	}

	/**
	 * Count the visitor's own rows for one view/filter.
	 *
	 * @param int    $user_id  User ID.
	 * @param bool   $only_wins Whether to count wins only.
	 * @param string $filter   all|high|points|balance|zib_card_pass|coupon|physical|virtual.
	 * @return int
	 */
	public function count_user_records( int $user_id, bool $only_wins, string $filter = 'all' ): int {
		$table = $this->schema->table( 'requests' );
		$where = $this->record_where( $user_id, $only_wins, $filter );

		return (int) $this->db->get_var(
			$this->db->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE {$where['sql']}",
				...$where['args']
			)
		);
	}

	/**
	 * One page of the visitor's own lottery rows.
	 *
	 * Only settled rows are readable here. `$only_wins` applies the same
	 * definition of a win as user_record_summary(); cancelled and failed awards
	 * stay visible in the complete history but are not counted as wins.
	 *
	 * @param int  $user_id   User ID.
	 * @param bool $only_wins Whether to return wins only.
	 * @param int    $page      Page number (1-based).
	 * @param int    $per_page  Page size.
	 * @param string $filter    all|high|points|balance|zib_card_pass|coupon|physical|virtual.
	 * @return array<int,object>
	 */
	public function user_records( int $user_id, bool $only_wins, int $page = 1, int $per_page = 10, string $filter = 'all' ): array {
		$table    = $this->schema->table( 'requests' );
		$per_page = max( 1, min( 50, $per_page ) );
		$page     = max( 1, $page );
		$where    = $this->record_where( $user_id, $only_wins, $filter );
		$args     = $where['args'];
		$args[] = $per_page;
		$args[] = ( $page - 1 ) * $per_page;

		return $this->db->get_results(
			$this->db->prepare(
				"SELECT id,game,prize_name,prize_type,prize_value,"
				. "CASE WHEN prize_type IN ('zib_card_pass','coupon') THEN prize_payload ELSE NULL END AS prize_payload,"
				. "award_status,created_at FROM {$table} WHERE {$where['sql']} ORDER BY created_at DESC,id DESC LIMIT %d OFFSET %d",
				...$args
			)
		);
	}

	/**
	 * Shared WHERE clause for the user list and its COUNT query.
	 *
	 * @param int    $user_id  User ID.
	 * @param bool   $only_wins Whether to restrict to wins.
	 * @param string $filter   Prize filter.
	 * @return array{sql:string,args:array<int,mixed>}
	 */
	private function record_where( int $user_id, bool $only_wins, string $filter ): array {
		$sql  = "user_id=%d AND award_status NOT IN ('processing','failed')";
		$args = array( $user_id );

		if ( ! $only_wins ) {
			return array( 'sql' => $sql, 'args' => $args );
		}

		$sql .= " AND prize_type<>'none' AND award_status IN (" . self::win_status_sql() . ')';

		if ( 'high' === $filter ) {
			$sql .= ' AND prize_type IN (' . self::HIGH_VALUE_SQL . ')';
		} elseif ( in_array( $filter, self::FILTER_TYPES, true ) ) {
			$sql .= ' AND prize_type=%s';
			$args[] = $filter;
		}

		return array( 'sql' => $sql, 'args' => $args );
	}

}
