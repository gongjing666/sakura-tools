<?php
/**
 * Immutable probability snapshot reads/writes.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Repositories;

use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * Snapshots are append-only; campaigns point at the current one.
 */
final class Snapshots {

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
	 * Request-scoped current snapshot per campaign key.
	 *
	 * A draw asks for it in the controller and again in the draw service, so the
	 * same JOIN ran twice per roll; snapshots are append-only, which makes the
	 * memo safe until a publish happens in the same request.
	 *
	 * @var array<string,object|null>
	 */
	private array $current_cache = array();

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
	 * Current snapshot of the active main campaign.
	 *
	 * @param string $campaign_key Campaign key.
	 * @return object|null
	 */
	public function current( string $campaign_key = 'main' ): ?object {
		if ( array_key_exists( $campaign_key, $this->current_cache ) ) {
			return $this->current_cache[ $campaign_key ];
		}

		$tables = $this->schema->tables();
		$sql    = "SELECT s.* FROM {$tables['campaigns']} c JOIN {$tables['probability_snapshots']} s ON s.id=c.current_snapshot_id WHERE c.campaign_key=%s AND c.status='active'";

		$row = $this->db->get_row( $this->db->prepare( $sql, $campaign_key ) );

		$this->current_cache[ $campaign_key ] = $row ? $row : null;

		return $this->current_cache[ $campaign_key ];
	}

	/**
	 * Drop the memo after a publish changed the campaign pointer.
	 *
	 * @param string|null $campaign_key Campaign key, or null for every key.
	 * @return void
	 */
	public function forget( ?string $campaign_key = null ): void {
		if ( null === $campaign_key ) {
			$this->current_cache = array();

			return;
		}

		unset( $this->current_cache[ $campaign_key ] );
	}

	/**
	 * One snapshot by primary key (idempotent replay path).
	 *
	 * @param int $snapshot_id Snapshot ID.
	 * @return object|null
	 */
	public function by_id( int $snapshot_id ): ?object {
		$table = $this->schema->table( 'probability_snapshots' );

		return $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE id=%d", $snapshot_id ) );
	}

	/**
	 * Insert one immutable snapshot row.
	 *
	 * @param array<string,mixed> $row Column values.
	 * @return int|false Insert id or false.
	 */
	public function insert( array $row ) {
		$this->forget();

		return $this->db->insert( $this->schema->table( 'probability_snapshots' ), $row );
	}

}
