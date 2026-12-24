<?php
/**
 * Object Cache Pro Redis adapter.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

use Throwable;

/**
 * Resolves the object cache's real Redis connection once.
 */
final class Wp_Redis_Connection implements Redis_Connection {

	/**
	 * Underlying connection.
	 *
	 * @var object
	 */
	private object $connection;

	/**
	 * Wrap a connection object.
	 *
	 * @param object $connection Object with a command() method.
	 */
	public function __construct( object $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Resolve the global object cache connection.
	 *
	 * @return self|null
	 */
	public static function from_object_cache(): ?self {
		global $wp_object_cache;

		if ( ! is_object( $wp_object_cache ) || ! method_exists( $wp_object_cache, 'connection' ) ) {
			return null;
		}

		try {
			$connection = $wp_object_cache->connection();
		} catch ( Throwable $exception ) {
			return null;
		}

		if ( ! is_object( $connection ) || ! method_exists( $connection, 'command' ) ) {
			return null;
		}

		return new self( $connection );
	}

	/**
	 * Run one command.
	 *
	 * @param string       $name Command name.
	 * @param array<mixed> $args Arguments.
	 * @return mixed
	 */
	public function command( string $name, array $args ) {
		return $this->connection->command( $name, $args );
	}

	/**
	 * Check the connection is alive.
	 *
	 * Object Cache Pro's cluster connection exposes ping() with no arguments;
	 * its command() forwards an empty argument list to RedisCluster::ping(),
	 * which requires a key or node address. Prefer the connection helper when
	 * it exists and fall back to a plain PING for single-node connections.
	 *
	 * @return bool
	 */
	public function ping(): bool {
		if ( method_exists( $this->connection, 'ping' ) ) {
			return (bool) $this->connection->ping();
		}

		$pong = $this->connection->command( 'ping', array() );

		return false !== $pong && null !== $pong && '' !== $pong;
	}
}
