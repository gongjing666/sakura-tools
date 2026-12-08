<?php
/**
 * Request event log.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Repositories;

use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * Append-only SQL for request_events.
 */
final class Events {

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
	 * Append one event with the next sequence number.
	 *
	 * @param int                 $request_id Request ID.
	 * @param string              $type       Event type.
	 * @param string              $status     Event status.
	 * @param array<string,mixed> $context    Context.
	 * @return bool
	 */
	public function add( int $request_id, string $type, string $status, array $context = array() ): bool {
		$table = $this->schema->table( 'request_events' );
		$json  = $context ? ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) : '';

		// MAX(event_seq)+1 is not atomic across connections. A short named lock
		// serializes the read+insert for callers that are not inside the draw
		// transaction (grants, claims, records), where no row lock protects it.
		$lock_name = 'sakura_lottery_events_' . $request_id;
		$locked    = false;
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$locked = 1 === (int) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s,1)', $lock_name ) );
			if ( $locked ) {
				break;
			}
			usleep( 50000 );
		}
		try {
			// With the lock, one insert is enough. Without it (named-lock
			// timeout), retry a few times so an autocommit caller can observe
			// the competing row and pick the next sequence.
			$tries = $locked ? 1 : 3;
			for ( $attempt = 0; $attempt < $tries; $attempt++ ) {
				$seq   = 1 + (int) $this->db->get_var( $this->db->prepare( "SELECT COALESCE(MAX(event_seq),0) FROM {$table} WHERE request_id=%d", $request_id ) );
				$saved = $this->db->insert(
					$table,
					array(
						'request_id'   => $request_id,
						'event_seq'    => $seq,
						'event_type'   => substr( preg_replace( '/[^a-z0-9_-]/', '', strtolower( $type ) ) ?: 'event', 0, 48 ),
						'event_status' => substr( preg_replace( '/[^a-z0-9_-]/', '', strtolower( $status ) ) ?: 'unknown', 0, 24 ),
						'context'      => is_string( $json ) ? $json : '',
						'created_at'   => $this->clock->now(),
					)
				);
				if ( false !== $saved ) {
					return true;
				}
				if ( $attempt + 1 < $tries ) {
					usleep( 50000 * ( $attempt + 1 ) );
				}
			}

			return false;
		} finally {
			if ( $locked ) {
				$this->db->query( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			}
		}
	}

	/**
	 * Events for one request in sequence order.
	 *
	 * @param int $request_id Request ID.
	 * @return array<int,object>
	 */
	public function for_request( int $request_id ): array {
		$table = $this->schema->table( 'request_events' );

		return $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE request_id=%d ORDER BY event_seq ASC", $request_id ) );
	}
}
