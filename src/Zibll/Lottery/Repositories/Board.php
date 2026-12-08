<?php
/**
 * Dice board and per-user state SQL.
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
 * SQL for boards, board_tiles and states.
 */
final class Board {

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
	 * Current board row for one campaign.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $board_key   Board key.
	 * @return object|null
	 */
	public function current( int $campaign_id, string $board_key = 'main' ): ?object {
		$table = $this->schema->table( 'boards' );

		return $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE campaign_id=%d AND board_key=%s LIMIT 1", $campaign_id, $board_key ) );
	}

	/**
	 * Tiles for one board, ordered by index.
	 *
	 * @param int $board_id Board ID.
	 * @return array<int,object>
	 */
	public function tiles( int $board_id ): array {
		$table = $this->schema->table( 'board_tiles' );

		return $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE board_id=%d AND status=1 ORDER BY tile_index ASC", $board_id ) );
	}

	/**
	 * Create the dice state row when missing.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function ensure_state( int $user_id ): bool {
		$table = $this->schema->table( 'states' );
		$rows  = $this->db->query(
			$this->db->prepare(
				"INSERT INTO {$table} (user_id,game,state_data,updated_at) VALUES (%d,'dice','',%s) ON DUPLICATE KEY UPDATE id=id",
				$user_id,
				$this->clock->now()
			)
		);

		return false !== $rows;
	}

	/**
	 * Read dice state, optionally locking it.
	 *
	 * @param int  $user_id    User ID.
	 * @param bool $for_update Add FOR UPDATE.
	 * @return array{board_id:int,position:int,laps:int}
	 * @throws RuntimeException When the lock row cannot be created.
	 */
	public function state( int $user_id, bool $for_update = false ): array {
		if ( $for_update && ! $this->ensure_state( $user_id ) ) {
			throw new RuntimeException( __( '无法初始化用户骰子棋盘状态。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Visitor-facing message; callers convert it to a WP_Error.
		}

		$table = $this->schema->table( 'states' );
		$lock  = $for_update ? ' FOR UPDATE' : '';
		$raw   = $this->db->get_var( $this->db->prepare( "SELECT IF(state_data IS NULL OR state_data='', '{}', state_data) FROM {$table} WHERE user_id=%d AND game='dice'{$lock}", $user_id ) );
		if ( $for_update && null === $raw ) {
			throw new RuntimeException( __( '无法读取用户骰子棋盘状态。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Visitor-facing message; callers convert it to a WP_Error.
		}
		$state = json_decode( (string) $raw, true );
		if ( ! is_array( $state ) ) {
			return array( 'board_id' => 0, 'position' => 0, 'laps' => 0 );
		}

		return array(
			'board_id' => (int) ( $state['board_id'] ?? 0 ),
			'position' => (int) ( $state['position'] ?? 0 ),
			'laps'     => (int) ( $state['laps'] ?? 0 ),
		);
	}

	/**
	 * Upsert dice state.
	 *
	 * @param int $user_id  User ID.
	 * @param int $position Position.
	 * @param int $laps     Laps.
	 * @param int $board_id Board ID.
	 * @return bool
	 */
	public function save_state( int $user_id, int $position, int $laps, int $board_id ): bool {
		$table = $this->schema->table( 'states' );
		$data  = array( 'board_id' => $board_id, 'position' => $position, 'laps' => $laps );
		$rows  = $this->db->query(
			$this->db->prepare(
				"INSERT INTO {$table} (user_id,game,state_data,updated_at) VALUES (%d,'dice',%s,%s) ON DUPLICATE KEY UPDATE state_data=VALUES(state_data),updated_at=VALUES(updated_at)",
				$user_id,
				(string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				$this->clock->now()
			)
		);

		return false !== $rows;
	}
}
