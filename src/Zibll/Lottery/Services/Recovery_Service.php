<?php
/**
 * Re-settles requests left admitted by a crash between the two transactions.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use WP_Error;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Requests;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Snapshots;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db_Errors;
use Sakura\ImageOptimizer\Support\Boundary;

/**
 * Scan admitted requests and settle them with their original snapshot.
 */
final class Recovery_Service {

	/**
	 * Default age before a request is considered abandoned.
	 */
	public const AGE_SECONDS = 120;

	/**
	 * Dependencies.
	 *
	 * @var array<string,object>
	 */
	private array $deps;

	/**
	 * Store dependencies.
	 *
	 * @param Db               $db         Database contract.
	 * @param Schema           $schema     Table gateway.
	 * @param Clock            $clock      Clock.
	 * @param Requests         $requests   Requests repository.
	 * @param Snapshots        $snapshots  Snapshots repository.
	 * @param Settlement_Service $settlement Settlement.
	 * @param Audit_Service    $audit      Audit.
	 */
	public function __construct( Db $db, Schema $schema, Clock $clock, Requests $requests, Snapshots $snapshots, Settlement_Service $settlement, Audit_Service $audit ) {
		$this->deps = array( 'db' => $db, 'schema' => $schema, 'clock' => $clock, 'requests' => $requests, 'snapshots' => $snapshots, 'settlement' => $settlement, 'audit' => $audit );
	}

	/**
	 * Recover abandoned admitted requests.
	 *
	 * @param int $limit Batch size.
	 * @param int $age   Minimum age in seconds.
	 * @return array{scanned:int,settled:int,failed:int,retry_wait:int}
	 */
	public function recover( int $limit = 20, int $age = self::AGE_SECONDS ): array {
		return (array) Boundary::worker(
			'lottery/worker/recover',
			fn() => $this->recover_worker( $limit, $age ),
			array()
		);
	}

	/**
	 * Recovery body; failures escape to recover().
	 *
	 * @param int $limit Batch size.
	 * @param int $age   Minimum age in seconds.
	 * @return array{scanned:int,settled:int,failed:int,retry_wait:int}
	 */
	private function recover_worker( int $limit = 20, int $age = self::AGE_SECONDS ): array {
		$table  = $this->deps['schema']->table( 'requests' );
		$cutoff = gmdate( 'Y-m-d H:i:s', (int) strtotime( $this->deps['clock']->now() ) - max( 1, $age ) );
		$rows   = $this->deps['db']->get_results(
			$this->deps['db']->prepare(
				"SELECT * FROM {$table} WHERE request_status='admitted' AND created_at<%s ORDER BY id ASC LIMIT %d",
				$cutoff,
				max( 1, $limit )
			)
		);

		$out = array( 'scanned' => 0, 'settled' => 0, 'failed' => 0, 'retry_wait' => 0 );
		foreach ( $rows as $row ) {
			++$out['scanned'];
			$id       = (int) $row->id;
			$snapshot = $this->deps['snapshots']->by_id( (int) $row->snapshot_id );
			if ( ! $snapshot ) {
				if ( $this->fail( $id, __( '快照缺失，无法恢复结算。', 'sakura-imgopt' ) ) ) {
					++$out['failed'];
				}
				continue;
			}

			$result = $this->deps['settlement']->settle( $id, (string) $row->request_uuid, (int) $row->user_id, (string) $row->game, $snapshot );
			if ( is_wp_error( $result ) ) {
				// A deadlock / record-changed error is safe to retry on the
				// next scan; flipping the row to failed would lose a draw
				// that never got its chance to settle.
				if ( $this->is_retryable( $result ) ) {
					++$out['retry_wait'];
					continue;
				}
				if ( $this->fail( $id, $result->get_error_message() ) ) {
					++$out['failed'];
				}
				continue;
			}
			++$out['settled'];
		}

		$this->deps['audit']->record( 'recovery', 'success', __( '恢复扫描完成', 'sakura-imgopt' ), $out, '', 0 );

		return $out;
	}

	/**
	 * Whether a settlement error is a transient database condition.
	 *
	 * @param WP_Error $error Settlement error.
	 * @return bool
	 */
	private function is_retryable( WP_Error $error ): bool {
		$data = $error->get_error_data();

		if ( is_array( $data ) && array_key_exists( 'retryable', $data ) ) {
			return (bool) $data['retryable'];
		}

		return Db_Errors::is_retryable( $error->get_error_message() );
	}

	/**
	 * Mark an unrecoverable request failed.
	 *
	 * @param int    $id      Request ID.
	 * @param string $message Error.
	 * @return bool True only when this call marked the row failed.
	 */
	private function fail( int $id, string $message ): bool {
		$now = $this->deps['clock']->now();
		if ( ! $this->deps['requests']->fail_admitted( $id, $message, $now ) ) {
			return false;
		}
		$this->deps['audit']->record( 'recovery', 'failed', $message, array( 'request_id' => $id ), '', 0 );

		return true;
	}
}
