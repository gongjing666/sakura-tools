<?php
/**
 * Clock contract for lottery services.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * Returns site-local MySQL timestamps.
 */
interface Clock {

	/**
	 * Current local MySQL datetime, e.g. 2026-12-01 10:00:00.
	 *
	 * @return string
	 */
	public function now(): string;

	/**
	 * Current local date, e.g. 2026-12-01.
	 *
	 * @return string
	 */
	public function today(): string;
}
