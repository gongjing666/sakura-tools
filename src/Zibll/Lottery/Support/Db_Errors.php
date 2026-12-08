<?php
/**
 * Database error classification shared by the draw and settlement halves.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * Decides whether a database failure is safe to retry.
 *
 * MariaDB reports 1020 (`Record has changed since last read`) when a row read
 * before a locking read/UPDATE changed under REPEATABLE READ. That is a
 * transient race, not a business condition, and retrying the whole idempotent
 * draw is safe because request_uuid is unique.
 */
final class Db_Errors {

	/**
	 * Whether the error text names a transient database failure.
	 *
	 * @param string $message Error text (SQL error, exception, or $wpdb->last_error).
	 * @return bool
	 */
	public static function is_retryable( string $message ): bool {
		$message = strtolower( $message );
		if ( '' === $message ) {
			return false;
		}

		$needles = array(
			'1213',              // Deadlock.
			'1205',              // Lock wait timeout.
			'1020',              // MariaDB record changed since last read.
			'deadlock',
			'lock wait timeout',
			'record has changed since last read',
			'try restarting transaction',
		);
		foreach ( $needles as $needle ) {
			if ( false !== strpos( $message, $needle ) ) {
				return true;
			}
		}

		return false;
	}
}
