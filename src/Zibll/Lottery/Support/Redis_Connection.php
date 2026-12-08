<?php
/**
 * Minimal Redis command contract.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * The only Redis surface admission needs.
 */
interface Redis_Connection {

	/**
	 * Run one command.
	 *
	 * @param string       $name Command name.
	 * @param array<mixed> $args Arguments.
	 * @return mixed
	 */
	public function command( string $name, array $args );
}
