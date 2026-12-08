<?php
/**
 * Transaction contract.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * Minimal explicit transaction control so services stay testable.
 */
interface Transaction {

	/**
	 * Begin a transaction.
	 *
	 * @return bool
	 */
	public function begin(): bool;

	/**
	 * Commit the current transaction.
	 *
	 * @return bool
	 */
	public function commit(): bool;

	/**
	 * Roll back the current transaction.
	 *
	 * @return bool
	 */
	public function rollback(): bool;
}
