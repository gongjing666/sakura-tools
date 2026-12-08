<?php
/**
 * Tests for the Redis admission service.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Admission_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Redis_Connection;

/**
 * Scripted Redis.
 */
final class AdmissionFakeRedis implements Redis_Connection {

	/**
	 * Scripted results.
	 *
	 * @var array<int,mixed>
	 */
	public array $results = array();

	/**
	 * Commands.
	 *
	 * @var array<int,array{name:string,args:array<mixed>}>
	 */
	public array $commands = array();

	/**
	 * Run one command.
	 *
	 * @param string       $name Command name.
	 * @param array<mixed> $args Args.
	 * @return mixed
	 */
	public function command( string $name, array $args ) {
		$this->commands[] = array( 'name' => $name, 'args' => $args );

		return array_shift( $this->results );
	}
}

/**
 * Admission contract tests.
 */
final class LotteryAdmissionTest extends TestCase {

	/**
	 * Set up options.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['sakura_test_options'][ Settings::OPTION ] = array();
	}

	/**
	 * Build a service with fixed salts and clock.
	 *
	 * @param AdmissionFakeRedis|null $redis Redis fake.
	 * @return Admission_Service
	 */
	private function service( ?AdmissionFakeRedis $redis ): Admission_Service {
		return new Admission_Service(
			$redis,
			new Settings(),
			'nonce-salt',
			'auth-salt',
			static fn(): int => 1000
		);
	}

	/**
	 * Success returns the member as ticket plus its hash.
	 *
	 * @return void
	 */
	public function test_admit_success(): void {
		$redis          = new AdmissionFakeRedis();
		$redis->results = array( array( 1, 'admitted', 5000 ) );

		$out = $this->service( $redis )->admit( 7, 'wheel', '11111111-1111-4111-8111-111111111111', 'ip', 3 );

		$this->assertSame( 3, $out['snapshot_id'] );
		$this->assertSame( 64, strlen( $out['ticket'] ) );
		$this->assertSame( 64, strlen( $out['hash'] ) );
		$this->assertNotSame( $out['ticket'], $out['hash'] );
		$this->assertSame( 'eval', $redis->commands[0]['name'] );
		$this->assertStringContainsString( '{sakura-lottery}', $redis->commands[0]['args'][1][0] );
	}

	/**
	 * An open breaker yields circuit_open with retry data.
	 *
	 * @return void
	 */
	public function test_circuit_open(): void {
		$redis          = new AdmissionFakeRedis();
		$redis->results = array( array( 0, 'circuit_open', 1234 ) );

		$result = $this->service( $redis )->admit( 7, 'wheel', '11111111-1111-4111-8111-111111111111', 'ip', 3 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'lottery_circuit_open', $result->get_error_code() );
		$this->assertSame( 1234, $result->get_error_data()['retry_after_ms'] );
		$this->assertStringContainsString( '保护', $result->get_error_message() );
	}

	/**
	 * A 2-second user limit maps to the legacy code.
	 *
	 * @return void
	 */
	public function test_user_rate_limit(): void {
		$redis          = new AdmissionFakeRedis();
		$redis->results = array( array( 0, 'user_2s', 2000 ) );

		$result = $this->service( $redis )->admit( 7, 'wheel', '11111111-1111-4111-8111-111111111111', 'ip', 3 );

		$this->assertSame( 'lottery_user_2s', $result->get_error_code() );
		$this->assertStringContainsString( '太快', $result->get_error_message() );
	}

	/**
	 * No Redis means fail closed, never a free pass.
	 *
	 * @return void
	 */
	public function test_missing_redis_fails_closed(): void {
		$result = $this->service( null )->admit( 7, 'wheel', '11111111-1111-4111-8111-111111111111', 'ip', 3 );

		$this->assertSame( 'admission_unavailable', $result->get_error_code() );
	}

	/**
	 * Release removes only the campaign lease.
	 *
	 * @return void
	 */
	public function test_release_removes_lease(): void {
		$redis = new AdmissionFakeRedis();
		$this->service( $redis )->release( str_repeat( 'a', 64 ), 3 );

		$this->assertSame( 'eval', $redis->commands[0]['name'] );
		$this->assertStringContainsString( 'lease:snapshot-3', $redis->commands[0]['args'][1][0] );
		$this->assertSame( str_repeat( 'a', 64 ), $redis->commands[0]['args'][1][1] );
		$this->assertSame( 1, $redis->commands[0]['args'][2] );
	}

	/**
	 * The breaker counter is returned for the caller's threshold logic.
	 *
	 * @return void
	 */
	public function test_record_database_failure(): void {
		$redis          = new AdmissionFakeRedis();
		$redis->results = array( 5 );

		$this->assertSame( 5, $this->service( $redis )->record_database_failure() );
		$this->assertStringContainsString( 'db-failures', $redis->commands[0]['args'][1][0] );
	}

	/**
	 * Limits are clamped to the documented ranges.
	 *
	 * @return void
	 */
	public function test_limits_are_clamped(): void {
		$GLOBALS['sakura_test_options'][ Settings::OPTION ] = array(
			'lottery_limit_user_2s'       => 99,
			'lottery_limit_user_minute'   => 999,
			'lottery_limit_concurrency'   => 0,
			'lottery_limit_campaign_second' => 5000,
		);

		$limits = $this->service( new AdmissionFakeRedis() )->limits();

		$this->assertSame( 5, $limits['user_2s'] );
		$this->assertSame( 300, $limits['user_minute'] );
		$this->assertSame( 1, $limits['concurrency'] );
		$this->assertSame( 1000, $limits['campaign_second'] );
	}
}
