<?php
/**
 * Redis connection adapter and environment PING checks.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Admin\Environment_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Wp_Redis_Connection;

/**
 * Single-node style connection without its own ping helper.
 */
final class RedisPingFallbackConnection {

	/**
	 * Commands seen.
	 *
	 * @var array<int,array{name:string,args:array<mixed>}>
	 */
	public array $commands = array();

	/**
	 * What command() returns.
	 *
	 * @var mixed
	 */
	public $result = true;

	/**
	 * Run one command.
	 *
	 * @param string       $name Command name.
	 * @param array<mixed> $args Arguments.
	 * @return mixed
	 */
	public function command( string $name, array $args ) {
		$this->commands[] = array(
			'name' => $name,
			'args' => $args,
		);

		return $this->result;
	}
}

/**
 * Cluster style connection: a bare PING command is invalid, but ping() exists.
 */
final class RedisPingClusterConnection {

	/**
	 * Calls to ping().
	 *
	 * @var int
	 */
	public int $pings = 0;

	/**
	 * Reject the bare command the old self-check sent to RedisCluster.
	 *
	 * @param string       $name Command name.
	 * @param array<mixed> $args Arguments.
	 * @return never
	 * @throws RuntimeException Always.
	 */
	public function command( string $name, array $args ): never {
		throw new RuntimeException( sprintf( 'unexpected command %s(%d args)', $name, count( $args ) ) );
	}

	/**
	 * Answer the health probe the way Object Cache Pro's wrapper does.
	 *
	 * @return bool
	 */
	public function ping(): bool {
		++$this->pings;

		return true;
	}
}

/**
 * Object cache exposing its Redis connection.
 */
final class RedisPingObjectCache {

	/**
	 * Underlying connection.
	 *
	 * @var object
	 */
	private object $connection;

	/**
	 * Store the connection.
	 *
	 * @param object $connection Redis connection.
	 */
	public function __construct( object $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Return the connection.
	 *
	 * @return object
	 */
	public function connection(): object {
		return $this->connection;
	}
}

/**
 * Covers the PING path used by the lottery environment self-check.
 */
final class LotteryRedisConnectionTest extends TestCase {

	/**
	 * Previous object cache global.
	 *
	 * @var mixed
	 */
	private $previous_wp_object_cache;

	/**
	 * Keep the object cache global isolated per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->previous_wp_object_cache    = $GLOBALS['wp_object_cache'] ?? null;
		$GLOBALS['sakura_test_options']    = array();
	}

	/**
	 * Restore globals.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ( null === $this->previous_wp_object_cache ) {
			unset( $GLOBALS['wp_object_cache'] );
		} else {
			$GLOBALS['wp_object_cache'] = $this->previous_wp_object_cache;
		}
		$GLOBALS['sakura_test_options'] = array();

		parent::tearDown();
	}

	/**
	 * Cluster connections answer through their own ping() helper.
	 *
	 * @return void
	 */
	public function test_cluster_ping_uses_connection_ping(): void {
		$connection = new RedisPingClusterConnection();
		$redis      = new Wp_Redis_Connection( $connection );

		self::assertTrue( $redis->ping() );
		self::assertSame( 1, $connection->pings );
	}

	/**
	 * Single-node connections still fall back to the PING command.
	 *
	 * @return void
	 */
	public function test_single_node_ping_falls_back_to_command(): void {
		$connection = new RedisPingFallbackConnection();
		$redis      = new Wp_Redis_Connection( $connection );

		self::assertTrue( $redis->ping() );
		self::assertSame( array( array( 'name' => 'ping', 'args' => array() ) ), $connection->commands );

		$connection->result = 'PONG';
		self::assertTrue( $redis->ping() );

		$connection->result = false;
		self::assertFalse( $redis->ping() );
	}

	/**
	 * The self-check reports OK instead of the cluster false alarm.
	 *
	 * @return void
	 */
	public function test_environment_redis_check_uses_cluster_ping(): void {
		$wpdb         = new \wpdb();
		$wpdb->prefix = 'wp_';
		foreach ( ( new Schema( 'wp_' ) )->tables() as $name ) {
			$wpdb->rows[] = (object) array(
				'name'           => $name,
				'storage_engine' => 'InnoDB',
			);
		}

		$connection                     = new RedisPingClusterConnection();
		$GLOBALS['wp_object_cache']     = new RedisPingObjectCache( $connection );
		$service                        = new Environment_Service( $wpdb );
		$checks                         = array_column( $service->checks(), null, 'key' );

		self::assertSame( '连接正常', $checks['redis']['value'] );
		self::assertSame( 'ok', $checks['redis']['tone'] );
		self::assertSame( 1, $connection->pings );
	}
}
