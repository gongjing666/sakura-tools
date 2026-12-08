<?php
/**
 * Publishes immutable probability snapshots from the current pool tables.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use RuntimeException;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Pools;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * Builds snapshot JSON, hashes it and points the campaign at it.
 */
final class Snapshot_Service {

	/**
	 * Algorithm version written into each snapshot.
	 */
	public const ALGORITHM = 'crypto_v1';

	/**
	 * Games stored in a pool snapshot.
	 */
	public const GAMES = array( 'wheel', 'scratch' );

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
	 * Pools repository.
	 *
	 * @var Pools
	 */
	private Pools $pools;

	/**
	 * Settings (optional; used for strict pool validation).
	 *
	 * @var Settings|null
	 */
	private ?Settings $settings;

	/**
	 * Store dependencies only.
	 *
	 * @param Db     $db     Database contract.
	 * @param Schema $schema Table gateway.
	 * @param Clock  $clock  Clock.
	 * @param Pools  $pools  Pools repository.
	 */
	public function __construct( Db $db, Schema $schema, Clock $clock, Pools $pools, ?Settings $settings = null ) {
		$this->db       = $db;
		$this->schema   = $schema;
		$this->clock    = $clock;
		$this->pools    = $pools;
		$this->settings = $settings;
	}

	/**
	 * Publish the current pool configuration. Caller owns the transaction.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $user_id     Publisher.
	 * @return array{id:int,hash:string,version:int}
	 */
	public function publish( int $campaign_id, int $user_id, bool $strict = false ): array {
		$now   = $this->clock->now();
		$pools = array();

		foreach ( self::GAMES as $game ) {
			$pool  = $this->pools->pool( $campaign_id, $game );
			$items = array();
			if ( $pool ) {
				foreach ( $this->pools->items( $campaign_id, $game ) as $item ) {
					if ( 1 !== (int) $item->item_status || 1 !== (int) $item->catalog_status || (int) $item->weight < 1 ) {
						continue;
					}
					$fulfillment = json_decode( (string) ( $item->fulfillment_json ?? '' ), true );
					$fulfillment = is_array( $fulfillment ) ? $fulfillment : array();
					$display     = json_decode( (string) ( $item->display_json ?? '' ), true );
					$display     = is_array( $display ) ? $display : array();
					$payload     = isset( $fulfillment['payload'] ) && is_array( $fulfillment['payload'] ) ? $fulfillment['payload'] : array();
					$items[] = array(
						'pool_id'                  => (int) $item->pool_id,
						'pool_item_id'             => (int) $item->pool_item_id,
						'prize_catalog_id'         => (int) $item->prize_catalog_id,
						'inventory_bucket_id'      => (int) $item->inventory_bucket_id,
						'weight'                   => (int) $item->weight,
						'per_user_limit'           => (int) $item->per_user_limit,
						'conflict_policy'          => (string) ( $item->conflict_policy ?? '' ),
						'sort_order'               => (int) $item->sort_order,
						'item_key'                 => (string) $item->item_key,
						'name'                     => (string) $item->name,
						'image_url'                => (string) ( $display['image_url'] ?? '' ),
						'prize_type'               => (string) $item->prize_type,
						'prize_value'              => (float) $item->prize_value,
						'payload'                  => (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
						'fulfillment_json'         => (string) ( $item->fulfillment_json ?? '' ),
						'display_json'             => (string) ( $item->display_json ?? '' ),
						'status'                   => 1,
						'catalog_status'           => 1,
						'stock_total'              => (int) $item->stock_total,
						'stock_remaining'          => (int) $item->stock_remaining,
						'plugin_stock_remaining'   => (int) $item->stock_remaining,
						'effective_stock_remaining' => (int) $item->stock_remaining,
					);
				}
			}
			// The shared pool owns every item it contributes; the legacy
			// per-game pool is only a fallback while the shared pool is empty.
			// Keep the snapshot's pool id aligned with the rows it contains so
			// request.pool_id and analytics point at the real owner.
			$pool_id = $items ? (int) $items[0]['pool_id'] : ( $pool ? (int) $pool->id : 0 );
			$pools[ $game ] = array(
				'id'    => $pool_id,
				'items' => $items,
			);
		}

		if ( $strict && $this->settings ) {
			foreach ( array( 'wheel', 'scratch' ) as $game ) {
				if ( $this->settings->bool( 'lottery_' . $game . '_enabled' ) && empty( $pools[ $game ]['items'] ) ) {
					throw new RuntimeException( sprintf( 'Enabled %s pool is empty.', $game ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal operator message.
				}
			}
		}

		$payload = array(
			'format'      => 'sakura-lottery-pools-v1',
			'campaign_id' => $campaign_id,
			'generated_at' => $now,
			'pools'       => $pools,
		);
		$json    = function_exists( 'wp_json_encode' ) ? wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$json    = is_string( $json ) ? $json : '{}';
		$hashable = $payload;
		unset( $hashable['generated_at'] );
		$hash_json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $hashable, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $hashable, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$hash      = hash( 'sha256', is_string( $hash_json ) ? $hash_json : '{}' );

		$table    = $this->schema->table( 'probability_snapshots' );
		$existing = $this->db->get_row( $this->db->prepare( "SELECT id,version FROM {$table} WHERE snapshot_hash=%s LIMIT 1", $hash ) );
		if ( $existing ) {
			$snapshot_id = (int) $existing->id;
			$version     = (int) $existing->version;
		} else {
			$version = 1 + (int) $this->db->get_var( $this->db->prepare( "SELECT COALESCE(MAX(version),0) FROM {$table} WHERE campaign_id=%d", $campaign_id ) );
			$public  = array();
			foreach ( $pools as $game => $pool ) {
				$total = 0;
				$visible = array();
				foreach ( $pool['items'] as $item ) {
					$stock = (int) $item['effective_stock_remaining'];
					if ( 0 === $stock ) {
						continue;
					}
					$visible[] = $item;
					$total    += $item['weight'];
				}
				$rows = array();
				foreach ( $visible as $item ) {
					$rows[] = array(
						'pool_item_id' => $item['pool_item_id'],
						'name'         => $item['name'],
						'prize_type'   => $item['prize_type'],
						'prize_value'  => $item['prize_value'],
						'weight'       => $item['weight'],
						'rate'         => $total > 0 ? $item['weight'] / $total : 0.0,
					);
				}
				$public[ $game ] = array( 'total_weight' => $total, 'items' => $rows );
			}
			$public_json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $public, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $public );

			$inserted = $this->db->insert(
				$table,
				array(
					'campaign_id'            => $campaign_id,
					'version'                => $version,
					'algorithm_version'      => self::ALGORITHM,
					'snapshot_json'          => $json,
					'public_probability_json' => is_string( $public_json ) ? $public_json : '{}',
					'snapshot_hash'          => $hash,
					'published_by'           => $user_id,
					'published_at'           => $now,
				)
			);
			if ( false === $inserted ) {
				throw new \RuntimeException( __( '无法写入概率快照。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller converts it to a WP_Error.
			}
			$snapshot_id = (int) $inserted;
		}

		$updated = $this->db->update(
			$this->schema->table( 'campaigns' ),
			array( 'current_snapshot_id' => $snapshot_id, 'updated_at' => $now ),
			array( 'id' => $campaign_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			throw new \RuntimeException( __( '无法更新活动当前快照。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller converts it to a WP_Error.
		}

		return array( 'id' => $snapshot_id, 'hash' => $hash, 'version' => $version );
	}
}
