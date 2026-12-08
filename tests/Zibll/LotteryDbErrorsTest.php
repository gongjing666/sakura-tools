<?php
/**
 * Tests for transient database error classification.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Recovery_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db_Errors;

/**
 * MariaDB 1020 / deadlock / lock-wait are retryable; business text is not.
 */
final class LotteryDbErrorsTest extends TestCase {

	/**
	 * Transient database failures are retryable.
	 *
	 * @return void
	 */
	public function test_transient_database_errors_are_retryable(): void {
		$messages = array(
			'SQLSTATE[40001]: Deadlock found when trying to get lock; try restarting transaction',
			'Lock wait timeout exceeded; try restarting transaction',
			'Record has changed since last read in table \'wp_sakura_lottery_inventory_buckets\'; try restarting transaction',
			'Error 1020: Record has changed since last read',
			'Error 1213: Deadlock found',
			'Error 1205: Lock wait timeout exceeded',
		);
		foreach ( $messages as $message ) {
			self::assertTrue( Db_Errors::is_retryable( $message ), $message );
		}
	}

	/**
	 * Business failures and empty strings are not retried.
	 *
	 * @return void
	 */
	public function test_business_failures_are_not_retryable(): void {
		self::assertFalse( Db_Errors::is_retryable( '' ) );
		self::assertFalse( Db_Errors::is_retryable( '奖品库存刚刚发生变化，本次不扣费也不计次数。' ) );
		self::assertFalse( Db_Errors::is_retryable( '本期奖励预算已用尽，本次不扣费也不计次数。' ) );
		self::assertFalse( Db_Errors::is_retryable( '操作太快了，请稍后再试。' ) );
	}

	/**
	 * Recovery distinguishes a retryable settlement error from a business one.
	 *
	 * @return void
	 */
	public function test_recovery_respects_the_retryable_error_flag(): void {
		$reflection = new ReflectionClass( Recovery_Service::class );
		$service    = $reflection->newInstanceWithoutConstructor();
		$method     = $reflection->getMethod( 'is_retryable' );

		self::assertTrue( $method->invoke( $service, new WP_Error( 'draw_failed', 'x', array( 'retryable' => true ) ) ) );
		self::assertFalse( $method->invoke( $service, new WP_Error( 'draw_failed', '资产不足', array( 'retryable' => false ) ) ) );
		self::assertTrue( $method->invoke( $service, new WP_Error( 'draw_failed', 'Deadlock found when trying to get lock' ) ) );
	}
}
