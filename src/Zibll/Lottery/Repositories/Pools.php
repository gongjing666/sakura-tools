<?php
/**
 * Pool and item reads for the pools admin page.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Repositories;

use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * SQL for campaigns, pools and their items.
 */
final class Pools {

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
	 * Request-scoped table existence cache.
	 *
	 * @var array<string,bool>
	 */
	private array $table_exists_cache = array();

	/**
	 * Main campaign row (active first).
	 *
	 * @return object|null
	 */
	public function campaign(): ?object {
		if ( ! $this->table_exists( 'campaigns' ) ) {
			return null;
		}

		$table = $this->schema->table( 'campaigns' );

		return $this->db->get_row( "SELECT * FROM {$table} WHERE campaign_key='main' AND status='active' LIMIT 1" );
	}

	/**
	 * Locked campaign row.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return object|null
	 */
	public function campaign_for_update( int $campaign_id ): ?object {
		$table = $this->schema->table( 'campaigns' );

		return $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE id=%d FOR UPDATE", $campaign_id ) );
	}

	/**
	 * Pool row for one game (or the shared pool).
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $game        shared|wheel|scratch.
	 * @return object|null
	 */
	public function pool( int $campaign_id, string $game ): ?object {
		$table = $this->schema->table( 'pools' );

		return $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE campaign_id=%d AND game=%s AND purpose='main' ORDER BY id ASC LIMIT 1", $campaign_id, $game ) );
	}

	/**
	 * Items a game draws from, including disabled ones.
	 *
	 * The admin edits one shared pool: per-item `audience` says whether an item
	 * belongs to the wheel, the scratch card or both, so a game read is the shared
	 * pool filtered by audience. Installs that have not filled the shared pool yet
	 * keep drawing from their legacy per-game pool — nothing is moved, the fallback
	 * only applies while the shared pool is still empty.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $game        shared|wheel|scratch.
	 * @return array<int,object>
	 */
	public function items( int $campaign_id, string $game ): array {
		if ( ! $this->table_exists( 'pools' ) ) {
			return array();
		}

		$shared = $this->select_items( $campaign_id, 'shared', 'shared' === $game ? '' : $game );

		if ( 'shared' === $game || $shared ) {
			return $shared;
		}

		return $this->select_items( $campaign_id, $game, '' );
	}

	/**
	 * Read one pool, optionally narrowed to what one game may draw.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $game        Pool `game` column value.
	 * @param string $audience    Empty for everything, otherwise wheel|scratch.
	 * @return array<int,object>
	 */
	private function select_items( int $campaign_id, string $game, string $audience ): array {
		$tables = $this->schema->tables();
		$sql    = "SELECT i.id AS pool_item_id,i.pool_id,i.prize_catalog_id,i.inventory_bucket_id,i.item_key,i.audience,i.weight,i.per_user_limit,i.sort_order,i.status AS item_status,i.conflict_policy,c.name,c.prize_type,c.prize_value,c.fulfillment_json,c.display_json,c.status AS catalog_status,b.stock_total,b.stock_remaining,b.inventory_key FROM {$tables['pools']} p JOIN {$tables['pool_items']} i ON i.pool_id=p.id JOIN {$tables['prize_catalog']} c ON c.id=i.prize_catalog_id JOIN {$tables['inventory_buckets']} b ON b.id=i.inventory_bucket_id WHERE p.campaign_id=%d AND p.game=%s AND p.purpose='main'";

		if ( '' !== $audience ) {
			$sql .= " AND i.audience IN ('both',%s)";
		}

		$sql .= ' ORDER BY i.sort_order ASC,i.id ASC';

		if ( '' !== $audience ) {
			return $this->db->get_results( $this->db->prepare( $sql, $campaign_id, $game, $audience ) );
		}

		return $this->db->get_results( $this->db->prepare( $sql, $campaign_id, $game ) );
	}

	/**
	 * Card bindings of every pool item in one campaign, except the given ids.
	 *
	 * The save path uses this to keep one theme batch bound to exactly one prize
	 * across the shared pool and the two legacy per-game pools. All statuses are
	 * included: a disabled item still reserves its batch, so re-enabling it later
	 * cannot silently duplicate a binding.
	 *
	 * @param int             $campaign_id Campaign ID.
	 * @param array<int,int>  $exclude_ids Items owned by the draft being saved.
	 * @return array<int,object>
	 */
	public function card_bindings( int $campaign_id, array $exclude_ids = array() ): array {
		if ( ! $this->table_exists( 'pools' ) ) {
			return array();
		}

		$tables = $this->schema->tables();
		$sql    = "SELECT i.id AS pool_item_id,p.game AS pool_game,c.name,c.fulfillment_json"
			. " FROM {$tables['pools']} p"
			. " JOIN {$tables['pool_items']} i ON i.pool_id=p.id"
			. " JOIN {$tables['prize_catalog']} c ON c.id=i.prize_catalog_id"
			. " WHERE p.campaign_id=%d AND c.prize_type IN ('zib_card_pass','coupon')";
		$args   = array( $campaign_id );
		$exclude = array_values( array_unique( array_filter( array_map( 'absint', $exclude_ids ) ) ) );

		if ( $exclude ) {
			$sql   .= ' AND i.id NOT IN (' . implode( ',', array_fill( 0, count( $exclude ), '%d' ) ) . ')';
			$args   = array_merge( $args, $exclude );
		}

		return $this->db->get_results( $this->db->prepare( $sql, ...$args ) );
	}

	/**
	 * Stable digest of the editable fields, used for optimistic concurrency.
	 *
	 * @param array<int,object> $items Items.
	 * @return string
	 */
	public function baseline( array $items ): string {
		$rows = array();
		foreach ( $items as $item ) {
			$row    = is_object( $item ) ? get_object_vars( $item ) : (array) $item;
			$rows[] = array(
				'id'             => (int) ( $row['pool_item_id'] ?? $row['id'] ?? 0 ),
				'catalog'        => (int) ( $row['prize_catalog_id'] ?? 0 ),
				'bucket'         => (int) ( $row['inventory_bucket_id'] ?? 0 ),
				'name'           => (string) ( $row['name'] ?? '' ),
				'type'           => (string) ( $row['prize_type'] ?? '' ),
				'value'          => (float) ( $row['prize_value'] ?? 0 ),
				'weight'         => (int) ( $row['weight'] ?? 0 ),
				'limit'          => (int) ( $row['per_user_limit'] ?? 0 ),
				'sort'           => (int) ( $row['sort_order'] ?? 0 ),
				'audience'       => (string) ( $row['audience'] ?? 'both' ),
				'item_status'    => (int) ( $row['item_status'] ?? 0 ),
				'catalog_status' => (int) ( $row['catalog_status'] ?? 0 ),
				'stock_total'    => (int) ( $row['stock_total'] ?? 0 ),
				'stock_remaining' => (int) ( $row['stock_remaining'] ?? 0 ),
			);
		}

		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		return hash( 'sha256', is_string( $json ) ? $json : '' );
	}

	/**
	 * Does a lottery table exist yet?
	 *
	 * @param string $key Schema key.
	 * @return bool
	 */
	private function table_exists( string $key ): bool {
		if ( array_key_exists( $key, $this->table_exists_cache ) ) {
			return $this->table_exists_cache[ $key ];
		}

		// A healthy install writes Schema::VERSION_OPTION only after every table
		// was created, and get_option() is served from the alloptions cache. That
		// makes the guard free on the common path; installs that never finished
		// (or lost a table) still verify against information_schema.
		if ( Schema::VERSION === (string) get_option( Schema::VERSION_OPTION, '' ) ) {
			$this->table_exists_cache[ $key ] = true;

			return true;
		}

		$table = $this->schema->table( $key );

		$this->table_exists_cache[ $key ] = (bool) $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $table ) );

		return $this->table_exists_cache[ $key ];
	}
}
