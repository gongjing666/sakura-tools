<?php
/**
 * WordPress clock implementation.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * Uses current_time(), i.e. the site timezone.
 */
final class System_Clock implements Clock {

	/**
	 * Current local datetime.
	 *
	 * @return string
	 */
	public function now(): string {
		return (string) current_time( 'mysql' );
	}

	/**
	 * Current local date.
	 *
	 * @return string
	 */
	public function today(): string {
		return (string) current_time( 'Y-m-d' );
	}
}
