<?php
/**
 * wpdb transaction implementation.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * START TRANSACTION / COMMIT / ROLLBACK through wpdb.
 */
final class Wp_Transaction implements Transaction {

	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Store the handle only.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Begin.
	 *
	 * @return bool
	 */
	public function begin(): bool {
		// Settlement reads a row, then locks/updates it later. Under the server
		// default REPEATABLE READ, MariaDB can raise 1020 ("Record has changed
		// since last read") when another request commits in between. READ
		// COMMITTED keeps the row locks and conditional updates intact without
		// that stale-snapshot error. Failure to set it is non-fatal; the
		// transaction still starts with the server default.
		$this->wpdb->query( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' );

		return false !== $this->wpdb->query( 'START TRANSACTION' );
	}

	/**
	 * Commit.
	 *
	 * @return bool
	 */
	public function commit(): bool {
		return false !== $this->wpdb->query( 'COMMIT' );
	}

	/**
	 * Roll back.
	 *
	 * @return bool
	 */
	public function rollback(): bool {
		return false !== $this->wpdb->query( 'ROLLBACK' );
	}
}
