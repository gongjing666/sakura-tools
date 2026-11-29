<?php
/**
 * Maintained counters for the user-folder cabinet.
 *
 * The cabinet sorts owners by how many files they uploaded inside a window
 * and by how many delete requests are waiting on review. Doing that with a
 * GROUP BY on every request does not scale past a few thousand accounts, so
 * the numbers live on the usage row and only the refresh below aggregates.
 *
 * Writes bump the counters, reads use them, and a throttled full refresh
 * (TTL below) repairs everything the increments cannot see: window expiry,
 * deletions, and rows that never existed.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Nboke\UserFiles\Services;

use Nboke\UserFiles\Repositories\Requests;
use Nboke\UserFiles\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the maintained count columns on sufm_usage.
 */
final class Counters {

	/**
	 * How long a refresh stays fresh, in seconds.
	 */
	public const TTL = 300;

	/**
	 * Option holding the last full refresh timestamp.
	 */
	private const REFRESHED_OPTION = 'sufm_counters_refreshed_at';

	/**
	 * Option used as a best-effort refresh lock.
	 */
	private const LOCK_OPTION = 'sufm_counters_lock';

	/**
	 * Range slug to column name. Anything else uses the lifetime total.
	 *
	 * @return array<string, string>
	 */
	public static function windows(): array {
		return array(
			'7d'   => 'recent_7d',
			'30d'  => 'recent_30d',
			'365d' => 'recent_365d',
		);
	}

	/**
	 * Column that holds the counter for a range.
	 *
	 * @param string $range 7d|30d|365d|all.
	 * @return string
	 */
	public static function column_for( string $range ): string {
		$range = sanitize_key( $range );

		if ( '' === $range ) {
			$range = '30d';
		}

		$columns = self::windows();

		return $columns[ $range ] ?? 'files_total';
	}

	/**
	 * Add or remove one pending delete request from an owner.
	 *
	 * @param int $owner_id Owner.
	 * @param int $delta    1 or -1.
	 * @return void
	 */
	public static function bump_pending( int $owner_id, int $delta ): void {
		global $wpdb;

		if ( 0 === $owner_id || 0 === $delta ) {
			return;
		}

		$usage = Schema::table( 'usage' );

		$wpdb->query( $wpdb->prepare( "UPDATE {$usage} SET pending_requests = GREATEST(0, CAST(pending_requests AS SIGNED) + %d) WHERE owner_id = %d", $delta, $owner_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Drop one file from the upload counters.
	 *
	 * Only the windows that still contain the file's created_at lose a count;
	 * the refresh below is the safety net for anything this misses.
	 *
	 * @param int    $owner_id   Owner.
	 * @param string $created_at UTC created timestamp of the file.
	 * @return void
	 */
	public static function release_upload( int $owner_id, string $created_at ): void {
		global $wpdb;

		if ( 0 === $owner_id ) {
			return;
		}

		$usage = Schema::table( 'usage' );
		$sets  = array( 'files_total = GREATEST(0, CAST(files_total AS SIGNED) - 1)' );
		$when  = strtotime( $created_at );
		$now   = time();

		if ( false !== $when ) {
			foreach ( self::windows() as $days => $column ) {
				if ( $when >= $now - (int) rtrim( $days, 'd' ) * 86400 ) {
					$sets[] = "{$column} = GREATEST(0, CAST({$column} AS SIGNED) - 1)";
				}
			}
		}

		$wpdb->query( $wpdb->prepare( "UPDATE {$usage} SET " . implode( ', ', $sets ) . ' WHERE owner_id = %d', $owner_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Refresh when the cache is older than the TTL.
	 *
	 * @return void
	 */
	public static function maybe_refresh(): void {
		$last = (int) get_option( self::REFRESHED_OPTION, 0 );

		if ( $last > 0 && ( time() - $last ) < self::TTL ) {
			return;
		}

		self::refresh();
	}

	/**
	 * Recompute every counter from the source tables.
	 *
	 * Two statements: the pending queue, then the upload windows plus the
	 * lifetime total. Both are grouped scans over small tables and run at most
	 * once per TTL, which is the whole point of the exercise.
	 *
	 * @return void
	 */
	public static function refresh(): void {
		global $wpdb;

		if ( ! self::lock() ) {
			return;
		}

		try {
			$usage    = Schema::table( 'usage' );
			$files    = Schema::table( 'files' );
			$requests = Schema::table( 'delete_requests' );

			$wpdb->query( $wpdb->prepare( "UPDATE {$usage} u LEFT JOIN (SELECT owner_id, COUNT(*) AS c FROM {$requests} WHERE status = %s GROUP BY owner_id) r ON r.owner_id = u.owner_id SET u.pending_requests = COALESCE(r.c, 0)", Requests::PENDING ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$usage} u LEFT JOIN (SELECT f.owner_id, COUNT(*) AS total, SUM(f.created_at >= %s) AS r7, SUM(f.created_at >= %s) AS r30, SUM(f.created_at >= %s) AS r365 FROM {$files} f INNER JOIN {$wpdb->posts} p ON p.ID = f.attachment_id AND p.post_type = 'attachment' AND p.post_status NOT IN ('trash','auto-draft') WHERE f.lifecycle <> 'purged' GROUP BY f.owner_id) c ON c.owner_id = u.owner_id SET u.files_total = COALESCE(c.total, 0), u.recent_7d = COALESCE(c.r7, 0), u.recent_30d = COALESCE(c.r30, 0), u.recent_365d = COALESCE(c.r365, 0), u.counters_at = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					gmdate( 'Y-m-d H:i:s', time() - 7 * 86400 ),
					gmdate( 'Y-m-d H:i:s', time() - 30 * 86400 ),
					gmdate( 'Y-m-d H:i:s', time() - 365 * 86400 ),
					gmdate( 'Y-m-d H:i:s' )
				)
			);
			update_option( self::REFRESHED_OPTION, (string) time(), false );
		} finally {
			self::unlock();
		}
	}

	/**
	 * Take the refresh lock, or steal it when the holder died.
	 *
	 * @return bool
	 */
	private static function lock(): bool {
		if ( add_option( self::LOCK_OPTION, (string) time(), '', false ) ) {
			return true;
		}

		$held = (int) get_option( self::LOCK_OPTION, 0 );

		if ( $held > 0 && ( time() - $held ) < 60 ) {
			return false;
		}

		update_option( self::LOCK_OPTION, (string) time(), false );

		return true;
	}

	/**
	 * Release the refresh lock.
	 *
	 * @return void
	 */
	private static function unlock(): void {
		delete_option( self::LOCK_OPTION );
	}
}
