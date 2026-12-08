<?php
/**
 * Per-user daily usage counters.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Repositories;

use RuntimeException;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * SQL for the daily table only.
 */
final class Daily {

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
	 * Create-if-missing then lock today's row.
	 *
	 * @param int    $user_id User ID.
	 * @param string $date    Y-m-d.
	 * @param string $game    Game key.
	 * @return object|null
	 * @throws RuntimeException When the counter cannot be initialized.
	 */
	public function lock( int $user_id, string $date, string $game ): ?object {
		$table = $this->schema->table( 'daily' );
		$now   = $this->clock->now();
		$saved = $this->db->query(
			$this->db->prepare(
				"INSERT INTO {$table} (user_id,usage_date,game,free_used,paid_used,total_used,updated_at) VALUES (%d,%s,%s,0,0,0,%s) ON DUPLICATE KEY UPDATE updated_at=VALUES(updated_at)",
				$user_id,
				$date,
				$game,
				$now
			)
		);
		if ( false === $saved ) {
			throw new RuntimeException( __( '无法初始化每日次数。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Visitor-facing message; callers convert it to a WP_Error.
		}

		return $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE user_id=%d AND usage_date=%s AND game=%s FOR UPDATE", $user_id, $date, $game ) );
	}

	/**
	 * Increment the free or paid counter.
	 *
	 * @param int  $id       Daily row ID.
	 * @param bool $use_free Free counter.
	 * @param bool $legacy_discard Unused placeholder kept for parity with the old signature.
	 * @return bool
	 */
	public function increment( int $id, bool $use_free, bool $legacy_discard = false ): bool {
		$table  = $this->schema->table( 'daily' );
		$column = $use_free ? 'free_used' : 'paid_used';
		$rows   = $this->db->query(
			$this->db->prepare(
				"UPDATE {$table} SET {$column}={$column}+1,total_used=total_used+1,updated_at=%s WHERE id=%d",
				$this->clock->now(),
				$id
			)
		);

		return 1 === $rows;
	}
}
