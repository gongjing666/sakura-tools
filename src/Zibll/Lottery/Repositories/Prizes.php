<?php
/**
 * Prize catalog, pool items and card-stock SQL.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Repositories;

use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Cards;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Theme_Assets;

/**
 * SQL for pool configuration and theme card stock.
 *
 * Effective stock is exposed as the plugin bucket stock; Prize_Service may
 * lower it with Theme_Assets card counts. The repository never touches the theme.
 */
final class Prizes {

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
	 * Theme assets (card stock), when wired.
	 *
	 * @var Theme_Assets|null
	 */
	private ?Theme_Assets $assets;

	/**
	 * Store dependencies only.
	 *
	 * @param Db     $db     Database contract.
	 * @param Schema $schema Table gateway.
	 * @param Clock  $clock  Clock.
	 */
	public function __construct( Db $db, Schema $schema, Clock $clock, ?Theme_Assets $assets = null ) {
		$this->db     = $db;
		$this->schema = $schema;
		$this->clock  = $clock;
		$this->assets = $assets;
	}

	/**
	 * Active pool items for one game.
	 *
	 * The admin edits one shared pool; per-item `audience` decides whether an
	 * item is shown for the wheel, the scratch card or both. Draws already use
	 * that shared pool through the snapshot, so the public display must read the
	 * same rows — reading the legacy per-game pool here made the wheel draw a
	 * prize that was not on the wheel at all (pointer on 谢谢参与, balance win).
	 * Installs without shared items keep the legacy per-game pool as fallback.
	 *
	 * @param string $game  wheel|scratch.
	 * @param int    $limit Maximum rows (0 = all).
	 * @return array<int,object>
	 */
	public function active( string $game, int $limit = 0 ): array {
		$limit = max( 0, min( 100, $limit ) );
		$rows  = $this->active_rows( 'shared', $game );

		if ( ! $rows ) {
			$rows = $this->active_rows( $game, '' );
		}

		return $this->decorate( $rows, $limit );
	}

	/**
	 * Active pool items for several games in one query.
	 *
	 * The lottery page shows the wheel and the scratch card together. Both read
	 * the same shared pool and differ only by `audience`, so a single query plus
	 * an in-PHP split replaces one query per game.
	 *
	 * @param array<int,string> $games wheel|scratch.
	 * @return array<string,array<int,object>>
	 */
	public function active_many( array $games ): array {
		$games = array_values( array_unique( array_filter( array_map( 'strval', $games ) ) ) );

		if ( ! $games ) {
			return array();
		}
		if ( 1 === count( $games ) ) {
			return array( $games[0] => $this->active( $games[0] ) );
		}

		$rows = $this->active_rows_for( 'shared', $games );
		$out  = array();
		$subsets = array();
		$sources = array();

		foreach ( $games as $game ) {
			$subset = array();
			foreach ( $rows as $row ) {
				$audience = (string) ( $row->audience ?? 'both' );
				if ( 'both' === $audience || $game === $audience ) {
					$subset[] = $row;
				}
			}
			if ( ! $subset ) {
				// Installs without shared items keep the legacy per-game pool.
				$subset = $this->active_rows( $game, '' );
			}

			$subsets[ $game ] = $subset;
			foreach ( $subset as $row ) {
				$config = $this->card_config( $row );
				if ( '' !== $config['type'] && '' !== $config['key'] ) {
					$sources[ $config['type'] ][] = $config['key'];
				}
			}
		}

		// Count every bound card group once, then decorate each game from that map.
		$card_counts = $this->count_cards( $sources );
		foreach ( $subsets as $game => $subset ) {
			$out[ $game ] = $this->decorate( $subset, 0, $card_counts );
		}

		return $out;
	}

	/**
	 * Turn raw pool rows into the visible prize list.
	 *
	 * Card prizes carry a theme inventory key; their real stock is the smaller of
	 * the plugin bucket and the unclaimed cards in that group, and a group with no
	 * cards left is hidden instead of being drawn for nothing.
	 *
	 * @param array<int,object>     $rows        Raw rows.
	 * @param int                   $limit       Maximum visible rows (0 = all).
	 * @param array<string,int>|null $card_counts Precomputed `type|key` counts.
	 * @return array<int,object>
	 */
	private function decorate( array $rows, int $limit = 0, ?array $card_counts = null ): array {
		if ( ! $rows ) {
			return array();
		}

		if ( null === $card_counts ) {
			$sources = array();
			foreach ( $rows as $row ) {
				$config = $this->card_config( $row );
				if ( '' !== $config['type'] && '' !== $config['key'] ) {
					$sources[ $config['type'] ][] = $config['key'];
				}
			}
			$card_counts = $this->count_cards( $sources );
		}

		$visible = array();
		foreach ( $rows as $row ) {
			$stock = (int) $row->stock_remaining;
			if ( Cards::is_prize( (string) ( $row->prize_type ?? '' ) ) ) {
				$config = $this->card_config( $row );
				$bound  = '' !== $config['type'] && '' !== $config['key'];
				$theme  = $bound ? (int) ( $card_counts[ $config['type'] . '|' . $config['key'] ] ?? 0 ) : 0;
				$stock  = $bound ? Cards::effective( (int) $row->stock_remaining, $theme ) : 0;
			}
			if ( 0 === $stock ) {
				continue;
			}
			$row->effective_stock_remaining = $stock;
			$display = json_decode( (string) ( $row->display_json ?? '' ), true );
			$row->image_url = is_array( $display ) ? (string) ( $display['image_url'] ?? '' ) : '';
			$visible[] = $row;
		}

		$limit = max( 0, min( 100, $limit ) );
		if ( $limit > 0 ) {
			$visible = array_slice( $visible, 0, $limit );
		}

		return $visible;
	}

	/**
	 * Theme card binding of one prize row.
	 *
	 * @param object $row Pool row.
	 * @return array{type:string,key:string}
	 */
	private function card_config( object $row ): array {
		$config = array( 'type' => '', 'key' => '' );
		if ( ! Cards::is_prize( (string) ( $row->prize_type ?? '' ) ) ) {
			return $config;
		}

		$fulfillment = json_decode( (string) ( $row->fulfillment_json ?? '' ), true );
		$payload     = is_array( $fulfillment ) && isset( $fulfillment['payload'] ) && is_array( $fulfillment['payload'] ) ? $fulfillment['payload'] : array();

		return array(
			'type' => strtolower( trim( (string) ( $payload['card_type'] ?? '' ) ) ),
			'key'  => trim( (string) ( $payload['inventory_key'] ?? '' ) ),
		);
	}

	/**
	 * Unclaimed card counts for a `type => keys` map.
	 *
	 * One query per type; the assets adapter memoises a repeated set.
	 *
	 * @param array<string,array<int,string>> $sources Inventory keys by type.
	 * @return array<string,int>
	 */
	private function count_cards( array $sources ): array {
		$out = array();
		if ( ! $this->assets || ! $sources ) {
			return $out;
		}

		foreach ( $sources as $type => $keys ) {
			foreach ( $this->assets->card_counts( (string) $type, array_values( array_unique( $keys ) ) ) as $key => $count ) {
				$out[ $type . '|' . $key ] = (int) $count;
			}
		}

		return $out;
	}

	/**
	 * Read one active pool, optionally narrowed to one game's audience.
	 *
	 * Kept separate so active() can try the shared pool first and fall back to
	 * the legacy per-game pool without duplicating the long SELECT.
	 *
	 * @param string $pool_game Pool `game` column value.
	 * @param string $audience  Empty for everything, otherwise wheel|scratch.
	 * @return array<int,object>
	 */
	private function active_rows( string $pool_game, string $audience ): array {
		return $this->active_rows_for( $pool_game, '' === $audience ? array() : array( $audience ) );
	}

	/**
	 * Read the shared pool once for every requested audience.
	 *
	 * @param string            $pool_game Pool `game` column value.
	 * @param array<int,string> $audiences Audiences (empty for everything).
	 * @return array<int,object>
	 */
	private function active_rows_for( string $pool_game, array $audiences ): array {
		$tables = $this->schema->tables();
		$sql    = "SELECT c.id,c.id AS prize_catalog_id,c.name,c.prize_type,c.prize_value,c.fulfillment_json,c.display_json,i.id AS pool_item_id,i.inventory_bucket_id,i.weight,i.sort_order,i.audience,b.stock_total,b.stock_remaining FROM {$tables['campaigns']} a JOIN {$tables['pools']} p ON p.campaign_id=a.id AND p.status=1 JOIN {$tables['pool_items']} i ON i.pool_id=p.id AND i.status=1 JOIN {$tables['prize_catalog']} c ON c.id=i.prize_catalog_id AND c.status=1 JOIN {$tables['inventory_buckets']} b ON b.id=i.inventory_bucket_id AND b.prize_catalog_id=c.id WHERE a.campaign_key=%s AND a.status='active' AND p.game=%s AND p.purpose='main' AND i.weight>0";
		$args   = array( 'main', $pool_game );

		if ( $audiences ) {
			$placeholders = implode( ',', array_fill( 0, count( $audiences ), '%s' ) );
			$sql         .= " AND i.audience IN ('both',{$placeholders})";
			$args         = array_merge( $args, $audiences );
		}

		$sql .= ' ORDER BY i.sort_order ASC,i.id ASC';

		return $this->db->get_results( $this->db->prepare( $sql, ...$args ) );
	}

	/**
	 * Bucket stock for a list of bucket ids.
	 *
	 * @param array<int,int> $ids Bucket ids.
	 * @return array<int,object>
	 */
	public function buckets( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}

		$table        = $this->schema->table( 'inventory_buckets' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		return $this->db->get_results( $this->db->prepare( "SELECT id,prize_catalog_id,stock_remaining FROM {$table} WHERE id IN ({$placeholders})", ...$ids ) );
	}

	/**
	 * Claim one unshipped card by type/source. Returns rows affected.
	 *
	 * @param string $card_table Theme card table name.
	 * @param string $type       Card type.
	 * @param string $source     Inventory key.
	 * @param string $marker     Shipped marker.
	 * @param string $now        Now.
	 * @return int|false
	 */
	public function claim_card( string $card_table, string $type, string $source, string $marker, string $now ) {
		$claimed = $this->db->query(
			$this->db->prepare(
				"UPDATE {$card_table} SET other=%s,modified_time=%s WHERE type=%s AND status='0' AND other=%s ORDER BY id ASC LIMIT 1",
				$marker,
				$now,
				$type,
				$source
			)
		);

		// A claimed card changes the unclaimed count; drop the request memo so a
		// later read in this same request cannot show the pre-claim stock.
		if ( $claimed && $this->assets && method_exists( $this->assets, 'flush_card_counts' ) ) {
			$this->assets->flush_card_counts();
		}

		return $claimed;
	}

	/**
	 * Find the claimed card row.
	 *
	 * @param string $card_table Theme card table name.
	 * @param string $type       Card type.
	 * @param string $marker     Shipped marker.
	 * @return object|null
	 */
	public function claimed_card( string $card_table, string $type, string $marker ): ?object {
		return $this->db->get_row(
			$this->db->prepare(
				"SELECT * FROM {$card_table} WHERE type=%s AND status='0' AND other=%s LIMIT 1 FOR UPDATE",
				$type,
				$marker
			)
		);
	}

	/**
	 * Write ownership metadata onto one card row.
	 *
	 * @param string $card_table Theme card table name.
	 * @param int    $id         Card id.
	 * @param string $type       Card type.
	 * @param string $marker     Shipped marker.
	 * @param string $meta       Serialized meta.
	 * @param string $now        Now.
	 * @return bool
	 */
	public function update_card_meta( string $card_table, int $id, string $type, string $marker, string $meta, string $now ): bool {
		$rows = $this->db->query(
			$this->db->prepare(
				"UPDATE {$card_table} SET meta=%s,modified_time=%s WHERE id=%d AND type=%s AND status='0' AND other=%s",
				$meta,
				$now,
				$id,
				$type,
				$marker
			)
		);

		return 1 === $rows;
	}

	/**
	 * Whether one pool item and its catalog row are still live.
	 *
	 * A request admitted against an old snapshot may settle much later (recovery,
	 * retry). Re-checking the live status before awarding prevents a delisted or
	 * deleted prize from being issued from the frozen snapshot.
	 *
	 * @param int $pool_item_id Pool item ID.
	 * @param int $catalog_id   Prize catalog ID.
	 * @return bool
	 */
	public function is_active_item( int $pool_item_id, int $catalog_id ): bool {
		$tables = $this->schema->tables();
		$sql    = "SELECT 1 FROM {$tables['pools']} p"
			. " JOIN {$tables['pool_items']} i ON i.pool_id=p.id"
			. " JOIN {$tables['prize_catalog']} c ON c.id=i.prize_catalog_id"
			. " WHERE i.id=%d AND i.prize_catalog_id=%d AND i.status=1 AND c.status=1 AND p.status=1 AND p.purpose='main' LIMIT 1";

		return 1 === (int) $this->db->get_var( $this->db->prepare( $sql, $pool_item_id, $catalog_id ) );
	}

	/**
	 * Lock one inventory bucket row.
	 *
	 * @param int $bucket_id  Bucket ID.
	 * @param int $catalog_id Prize catalog ID.
	 * @return object|null
	 */
	public function lock_bucket( int $bucket_id, int $catalog_id ): ?object {
		$table = $this->schema->table( 'inventory_buckets' );

		return $this->db->get_row( $this->db->prepare( "SELECT stock_total,stock_remaining FROM {$table} WHERE id=%d AND prize_catalog_id=%d FOR UPDATE", $bucket_id, $catalog_id ) );
	}

	/**
	 * Consume one unit when stock is positive.
	 *
	 * @param int $bucket_id  Bucket ID.
	 * @param int $catalog_id Prize catalog ID.
	 * @return bool
	 */
	public function consume_bucket( int $bucket_id, int $catalog_id ): bool {
		$table = $this->schema->table( 'inventory_buckets' );
		$rows  = $this->db->query(
			$this->db->prepare(
				"UPDATE {$table} SET stock_remaining=stock_remaining-1,lock_version=lock_version+1,updated_at=%s WHERE id=%d AND prize_catalog_id=%d AND stock_remaining>0",
				$this->clock->now(),
				$bucket_id,
				$catalog_id
			)
		);

		return 1 === $rows;
	}
}
