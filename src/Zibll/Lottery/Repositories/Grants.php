<?php
/**
 * Grant outbox: enqueue and worker transitions.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Repositories;

use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * SQL for the grants table only; delivery semantics live in Grant_Service.
 */
final class Grants {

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
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Store dependencies only.
	 *
	 * @param Db     $db     Database contract.
	 * @param Schema $schema Table gateway.
	 * @param Clock  $clock  Clock.
	 */
	public function __construct( Db $db, Schema $schema, Clock $clock ) {
		$this->db     = $db;
		$this->schema = $schema;
		$this->clock  = $clock;
	}

	/**
	 * Idempotent enqueue.
	 *
	 * @param string              $key         Idempotency key.
	 * @param int                 $request_id  Request ID.
	 * @param int                 $user_id     User ID.
	 * @param int                 $catalog_id  Prize catalog ID.
	 * @param string              $operation   award_physical|award_virtual.
	 * @param array<string,mixed> $payload     Grant payload.
	 * @return bool
	 */
	public function enqueue( string $key, int $request_id, int $user_id, int $catalog_id, string $operation, array $payload ): bool {
		$table = $this->schema->table( 'grants' );
		$now   = $this->clock->now();
		$json  = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$ok    = $this->db->query(
			$this->db->prepare(
				"INSERT INTO {$table} (idempotency_key,request_id,user_id,prize_catalog_id,operation,grant_status,payload,attempt_count,next_attempt_at,last_error,created_at,updated_at) VALUES (%s,%d,%d,%d,%s,'pending',%s,0,%s,'',%s,%s) ON DUPLICATE KEY UPDATE id=id",
				$key,
				$request_id,
				$user_id,
				$catalog_id,
				$operation,
				$json,
				$now,
				$now,
				$now
			)
		);

		return false !== $ok;
	}

	/**
	 * Due grants in id order.
	 *
	 * @param int $limit Batch size.
	 * @return array<int,object>
	 */
	public function due( int $limit = 20 ): array {
		$table = $this->schema->table( 'grants' );

		return $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM {$table} WHERE grant_status IN ('pending','retry_wait') AND (next_attempt_at IS NULL OR next_attempt_at<=%s) ORDER BY id ASC LIMIT %d",
				$this->clock->now(),
				max( 1, $limit )
			)
		);
	}

	/**
	 * Recover leases left by a crashed worker.
	 *
	 * @param int $stale_seconds Age threshold.
	 * @return int Rows recovered.
	 */
	public function recover_expired_leases( int $stale_seconds = 600 ): int {
		$table = $this->schema->table( 'grants' );
		$now   = $this->clock->now();
		$stale = gmdate( 'Y-m-d H:i:s', (int) strtotime( $now ) - $stale_seconds );
		$rows  = $this->db->query(
			$this->db->prepare(
				"UPDATE {$table} SET grant_status='retry_wait',next_attempt_at=%s,last_error='worker lease expired',updated_at=%s WHERE grant_status='processing' AND updated_at<%s",
				$now,
				$now,
				$stale
			)
		);

		return false === $rows ? 0 : (int) $rows;
	}

	/**
	 * Claim one grant for this worker.
	 *
	 * @param int $id Grant ID.
	 * @return bool
	 */
	public function claim( int $id ): bool {
		$table   = $this->schema->table( 'grants' );
		$claimed = $this->db->query(
			$this->db->prepare(
				"UPDATE {$table} SET grant_status='processing',attempt_count=attempt_count+1,updated_at=%s WHERE id=%d AND grant_status IN ('pending','retry_wait')",
				$this->clock->now(),
				$id
			)
		);

		return 1 === $claimed;
	}

	/**
	 * Move a grant to a terminal or retry state.
	 *
	 * @param int         $id           Grant ID.
	 * @param string      $status       New status.
	 * @param string      $error        Last error (empty when none).
	 * @param string|null $next_attempt Next attempt datetime, null clears it.
	 * @return bool
	 */
	public function mark( int $id, string $status, string $error, ?string $next_attempt ): bool {
		$table = $this->schema->table( 'grants' );
		$now   = $this->clock->now();

		if ( null === $next_attempt ) {
			$sql = "UPDATE {$table} SET grant_status=%s,last_error=%s,next_attempt_at=NULL,updated_at=%s WHERE id=%d";
			$rows = $this->db->query( $this->db->prepare( $sql, $status, $error, $now, $id ) );
		} else {
			$sql  = "UPDATE {$table} SET grant_status=%s,last_error=%s,next_attempt_at=%s,updated_at=%s WHERE id=%d";
			$rows = $this->db->query( $this->db->prepare( $sql, $status, $error, $next_attempt, $now, $id ) );
		}

		return false !== $rows;
	}

	/**
	 * Counts grouped by status.
	 *
	 * @return array<string,int>
	 */
	public function counts(): array {
		$table = $this->schema->table( 'grants' );
		$rows  = $this->db->get_results( "SELECT grant_status, COUNT(*) AS total FROM {$table} GROUP BY grant_status" );
		$out   = array();

		foreach ( $rows as $row ) {
			$status         = isset( $row->grant_status ) ? (string) $row->grant_status : '';
			$out[ $status ] = isset( $row->total ) ? (int) $row->total : 0;
		}

		return $out;
	}
}
