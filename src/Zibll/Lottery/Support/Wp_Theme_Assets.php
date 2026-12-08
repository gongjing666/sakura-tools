<?php
/**
 * zibll-backed theme asset adapter.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * Isolates every zibpay function and the card password table.
 */
final class Wp_Theme_Assets implements Theme_Assets {

	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Request-scoped points cache.
	 *
	 * @var array<int,int>
	 */
	private array $points_cache = array();

	/**
	 * Request-scoped balance cache.
	 *
	 * @var array<int,float>
	 */
	private array $balance_cache = array();

	/**
	 * Request-scoped card inventory counts, keyed by type and source set.
	 *
	 * @var array<string,array<string,int>>
	 */
	private array $card_counts_cache = array();

	/**
	 * Request-scoped batch table (available/total), or null before the first read.
	 *
	 * @var array<int,array{type:string,key:string,available:int,total:int}>|null
	 */
	private ?array $card_batches_cache = null;

	/**
	 * Store the handle only.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Are all zibpay asset functions available?
	 *
	 * @return bool
	 */
	public function available(): bool {
		return function_exists( 'zibpay_get_user_points' ) && function_exists( 'zibpay_get_user_balance' ) && function_exists( 'zibpay_update_user_points' ) && function_exists( 'zibpay_update_user_balance' );
	}

	/**
	 * User points.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public function points( int $user_id ): int {
		if ( array_key_exists( $user_id, $this->points_cache ) ) {
			return $this->points_cache[ $user_id ];
		}

		$this->points_cache[ $user_id ] = function_exists( 'zibpay_get_user_points' ) ? (int) zibpay_get_user_points( $user_id ) : 0;

		return $this->points_cache[ $user_id ];
	}

	/**
	 * User balance.
	 *
	 * @param int $user_id User ID.
	 * @return float
	 */
	public function balance( int $user_id ): float {
		if ( array_key_exists( $user_id, $this->balance_cache ) ) {
			return $this->balance_cache[ $user_id ];
		}

		$this->balance_cache[ $user_id ] = function_exists( 'zibpay_get_user_balance' ) ? (float) zibpay_get_user_balance( $user_id ) : 0.0;

		return $this->balance_cache[ $user_id ];
	}

	/**
	 * Apply a signed asset change.
	 *
	 * @param int    $user_id   User ID.
	 * @param string $type      points|balance.
	 * @param float  $value     Signed amount.
	 * @param string $order_num Deterministic order number.
	 * @param string $label     Theme record label.
	 * @param string $desc      Description.
	 * @return bool
	 */
	public function update( int $user_id, string $type, float $value, string $order_num, string $label, string $desc ): bool {
		$data = array(
			'order_num' => $order_num,
			'value'     => $value,
			'type'      => $label,
			'desc'      => wp_strip_all_tags( $desc ),
		);

		if ( 'points' === $type ) {
			$ok = function_exists( 'zibpay_update_user_points' ) && (bool) zibpay_update_user_points( $user_id, $data );
			unset( $this->points_cache[ $user_id ] );

			return $ok;
		}
		if ( 'balance' === $type ) {
			$ok = function_exists( 'zibpay_update_user_balance' ) && (bool) zibpay_update_user_balance( $user_id, $data );
			unset( $this->balance_cache[ $user_id ] );

			return $ok;
		}

		return false;
	}

	/**
	 * Theme card password table.
	 *
	 * @return string
	 */
	public function card_table(): string {
		return $this->wpdb->prefix . 'zibpay_card_password';
	}

	/**
	 * Count unclaimed cards by inventory key.
	 *
	 * @param string            $type    Card type.
	 * @param array<int,string> $sources Inventory keys.
	 * @return array<string,int>
	 */
	public function card_counts( string $type, array $sources ): array {
		$sources = array_values( array_unique( array_filter( array_map( 'strval', $sources ) ) ) );
		if ( ! $sources ) {
			return array();
		}

		// The /lucky read model asks for the same card group once per pool game,
		// so the same COUNT(*) ran twice per page view. The set is sorted into the
		// cache key so a different group still reaches the database.
		sort( $sources );
		$cache_key = $type . '|' . implode( "\x1f", $sources );
		if ( isset( $this->card_counts_cache[ $cache_key ] ) ) {
			return $this->card_counts_cache[ $cache_key ];
		}

		$table        = $this->card_table();
		$placeholders = implode( ',', array_fill( 0, count( $sources ), '%s' ) );
		$rows         = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT other AS source_key,COUNT(*) AS total FROM {$table} WHERE type=%s AND status='0' AND other IN ({$placeholders}) GROUP BY other",
				...array_merge( array( $type ), $sources )
			)
		);
		$out          = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row->source_key ] = (int) $row->total;
		}

		$this->card_counts_cache[ $cache_key ] = $out;

		return $out;
	}

	/**
	 * Drop the card count memo, for a request that claims a card and reads again.
	 *
	 * @return void
	 */
	public function flush_card_counts(): void {
		$this->card_counts_cache = array();
		$this->card_batches_cache = null;
	}

	/**
	 * Every card batch the theme created, exhausted batches included.
	 *
	 * Delivery markers rewrite `other` (`<batch>_shipped_<order>`), which used to
	 * make a spent batch disappear from the picker and silently drop the binding
	 * when the item was edited. The CASE folds markers back onto their source
	 * batch, so the select keeps the row and the count tells the truth.
	 *
	 * @return array<int,array{type:string,key:string,available:int,total:int}>
	 */
	public function card_batches(): array {
		if ( null !== $this->card_batches_cache ) {
			return $this->card_batches_cache;
		}

		$table = $this->card_table();
		$types = Cards::TYPES;
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$sql   = "SELECT type,"
			. " CASE WHEN other LIKE '%%\\_shipped\\_%%'"
			. " THEN SUBSTRING_INDEX(other,'_shipped_',1)"
			. ' ELSE other END AS batch,'
			. " COUNT(*) AS total,"
			. " SUM(CASE WHEN status='0' AND other NOT LIKE '%%\\_shipped\\_%%' THEN 1 ELSE 0 END) AS available"
			. " FROM {$table}"
			. " WHERE type IN ({$in}) AND other IS NOT NULL AND other<>''"
			. ' GROUP BY type,batch ORDER BY type,batch';
		$rows  = $this->wpdb->get_results( $this->wpdb->prepare( $sql, ...$types ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from card_table(), placeholders cover the values.
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'type'      => (string) $row->type,
				'key'       => (string) $row->batch,
				'available' => (int) $row->available,
				'total'     => (int) $row->total,
			);
		}

		$this->card_batches_cache = $out;

		return $out;
	}

	/**
	 * Clear WordPress and zibll caches after an asset write.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function invalidate( int $user_id ): void {
		unset( $this->points_cache[ $user_id ], $this->balance_cache[ $user_id ] );
		if ( function_exists( 'clean_user_cache' ) ) {
			clean_user_cache( $user_id );
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'user_meta_' . $user_id, 'zib_option_meta_data' );
		}
	}
}
