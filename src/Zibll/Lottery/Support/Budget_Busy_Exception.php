<?php
/**
 * A short-wait budget reservation missed because every shard was busy.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * Signals a transient budget queue miss; the caller may retry with backoff.
 */
final class Budget_Busy_Exception extends \RuntimeException {

	/**
	 * Suggested retry delay.
	 *
	 * @var int
	 */
	private int $retry_after_ms;

	/**
	 * Store the retry hint.
	 *
	 * @param int $retry_after_ms Milliseconds.
	 */
	public function __construct( int $retry_after_ms = 50 ) {
		$this->retry_after_ms = max( 10, $retry_after_ms );
		parent::__construct( __( '抽奖预算服务繁忙，请稍后再试。', 'sakura-imgopt' ) );
	}

	/**
	 * Suggested retry delay for the REST error.
	 *
	 * @return int
	 */
	public function retry_after_ms(): int {
		return $this->retry_after_ms;
	}
}
