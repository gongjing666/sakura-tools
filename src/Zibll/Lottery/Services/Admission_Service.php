<?php
/**
 * Redis-backed admission: rate limits, concurrency lease and circuit breaker.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use Throwable;
use WP_Error;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Redis_Connection;

/**
 * Faithful port of ZSE_Lottery_Admission.
 *
 * The Lua script, key layout and error codes match 2.66.1; the namespace tag
 * changes to the new plugin so old and new deployments never share counters.
 */
final class Admission_Service {

	/**
	 * Key namespace tag.
	 */
	public const KEY_TAG = '{sakura-lottery}';

	/**
	 * Redis connection, null when the object cache exposes none.
	 *
	 * @var Redis_Connection|null
	 */
	private ?Redis_Connection $redis;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Salt for member ids.
	 *
	 * @var string
	 */
	private string $nonce_salt;

	/**
	 * Salt for tickets.
	 *
	 * @var string
	 */
	private string $auth_salt;

	/**
	 * Millisecond clock.
	 *
	 * @var callable():int
	 */
	private $now_ms;

	/**
	 * Store dependencies only.
	 *
	 * @param Redis_Connection|null $redis      Redis connection.
	 * @param Settings              $settings   Settings.
	 * @param string                $nonce_salt Nonce salt.
	 * @param string                $auth_salt  Auth salt.
	 * @param callable|null         $now_ms     Millisecond clock.
	 */
	public function __construct( ?Redis_Connection $redis, Settings $settings, string $nonce_salt = '', string $auth_salt = '', ?callable $now_ms = null ) {
		$this->redis      = $redis;
		$this->settings   = $settings;
		$this->nonce_salt = $nonce_salt;
		$this->auth_salt  = $auth_salt;
		$this->now_ms     = $now_ms ?? static function (): int {
			return (int) floor( microtime( true ) * 1000 );
		};
	}

	/**
	 * Admit one request.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $game       Game key.
	 * @param string $uuid       Request UUID.
	 * @param string $ip_hash    Hashed IP.
	 * @param int    $snapshot_id Snapshot ID.
	 * @return array{ticket:string,snapshot_id:int,hash:string}|WP_Error
	 */
	public function admit( int $user_id, string $game, string $uuid, string $ip_hash, int $snapshot_id ) {
		if ( ! $this->redis ) {
			$this->emit( 'unavailable', 'redis_missing' );

			return new WP_Error( 'admission_unavailable', __( '抽奖保护服务暂不可用，请稍后再试。', 'sakura-imgopt' ), array( 'status' => 503 ) );
		}

		$limits      = $this->limits();
		$now_ms      = (int) ( $this->now_ms )();
		$member      = hash_hmac( 'sha256', $user_id . '|' . $game . '|' . $uuid, $this->nonce_salt );
		$ticket      = hash_hmac( 'sha256', $member . '|' . $now_ms, $this->auth_salt );
		$snapshot_id = max( 1, $snapshot_id );
		$tag         = self::KEY_TAG;
		$keys        = array(
			'zse:lottery:' . $tag . ':breaker',
			'zse:lottery:' . $tag . ':lease:snapshot-' . $snapshot_id,
			'zse:lottery:' . $tag . ':u2:' . $user_id,
			'zse:lottery:' . $tag . ':um:' . $user_id,
			'zse:lottery:' . $tag . ':ipm:' . substr( $ip_hash, 0, 64 ),
			'zse:lottery:' . $tag . ':snapshot-sec:' . $snapshot_id,
			'zse:lottery:' . $tag . ':global-sec',
		);

		$args = array(
			$now_ms,
			$limits['lease_ttl_ms'],
			$member,
			$limits['concurrency'],
			$limits['user_2s'],
			'user_2s',
			2000,
			$limits['user_minute'],
			'user_minute',
			60000,
			$limits['ip_minute'],
			'ip_minute',
			60000,
			$limits['campaign_second'],
			'campaign_second',
			1000,
			$limits['global_second'],
			'global_second',
			1000,
		);

		try {
			$result = $this->redis->command( 'eval', array( $this->lua_admit(), array_merge( $keys, $args ), count( $keys ) ) );
		} catch ( Throwable $exception ) {
			$this->emit( 'unavailable', 'redis_error' );

			return new WP_Error( 'admission_unavailable', __( '抽奖保护服务暂不可用，请稍后再试。', 'sakura-imgopt' ) );
		}

		if ( ! is_array( $result ) || empty( $result[0] ) ) {
			$reason  = is_array( $result ) && isset( $result[1] ) ? strtolower( preg_replace( '/[^a-z0-9_]/', '', (string) $result[1] ) ) : 'limited';
			$retry   = is_array( $result ) && isset( $result[2] ) ? max( 0, (int) $result[2] ) : 1000;
			$this->emit( 'limited', $reason, array( 'retry_after_ms' => $retry ) );
			$message = __( '请求较多，请稍后再试。', 'sakura-imgopt' );
			if ( 'circuit_open' === $reason ) {
				$message = __( '抽奖服务正在短暂保护中，请稍后再试。', 'sakura-imgopt' );
			} elseif ( 'user_2s' === $reason || 'user_minute' === $reason ) {
				$message = __( '操作太快了，请稍后再试。', 'sakura-imgopt' );
			}

			return new WP_Error(
				'lottery_' . ( $reason ? $reason : 'limited' ),
				$message,
				array(
					'status'         => 'circuit_open' === $reason ? 503 : 429,
					'retry_after_ms' => $retry,
				)
			);
		}

		return array(
			'ticket'      => $member,
			'snapshot_id' => $snapshot_id,
			'hash'        => hash( 'sha256', $ticket ),
		);
	}

	/**
	 * Release the campaign concurrency lease; rate counters stay.
	 *
	 * @param string $ticket      Member.
	 * @param int    $snapshot_id Snapshot ID.
	 * @return void
	 */
	/**
	 * Emit an operational protection event without exposing identifiers.
	 *
	 * @param string              $event  Event name.
	 * @param string              $reason Reason code.
	 * @param array<string,mixed> $extra  Extra safe fields.
	 * @return void
	 */
	private function emit( string $event, string $reason, array $extra = array() ): void {
		if ( function_exists( 'do_action' ) ) {
			do_action( 'sakura_lottery_protection_event', $event, $reason, $extra );
		}
	}

	public function release( string $ticket, int $snapshot_id ): void {
		if ( 64 !== strlen( $ticket ) || ! $this->redis ) {
			return;
		}

		try {
			// Use the same eval channel as admission: the object-cache
			// connection's direct zrem path does not reliably remove the
			// member on Object Cache Pro, leaving leases until their TTL.
			$this->redis->command(
				'eval',
				array(
					'return redis.call("ZREM", KEYS[1], ARGV[1])',
					array( 'zse:lottery:' . self::KEY_TAG . ':lease:snapshot-' . max( 1, $snapshot_id ), $ticket ),
					1,
				)
			);
		} catch ( Throwable $exception ) {
			// The lease TTL is the crash-safe fallback.
			unset( $exception );
		}
	}

	/**
	 * Record a retryable database failure and open the breaker at threshold.
	 *
	 * @return int Failure count, 0 when unavailable.
	 */
	public function record_database_failure(): int {
		if ( ! $this->redis ) {
			return 0;
		}

		try {
			$count = (int) $this->redis->command(
				'eval',
				array(
					$this->lua_failure(),
					array(
						'zse:lottery:' . self::KEY_TAG . ':db-failures',
						'zse:lottery:' . self::KEY_TAG . ':breaker',
						60000,
						5,
						30000,
					),
					2,
				)
			);

			$this->emit( 'database_failure', 'count', array( 'count' => $count ) );

			return $count;
		} catch ( Throwable $exception ) {
			return 0;
		}
	}

	/**
	 * Bounded limits from settings.
	 *
	 * @return array<string,int>
	 */
	public function limits(): array {
		return array(
			'user_2s'         => max( 1, min( 5, $this->settings->int( 'lottery_limit_user_2s' ) ) ),
			'user_minute'     => max( 1, min( 300, $this->settings->int( 'lottery_limit_user_minute' ) ) ),
			'ip_minute'       => max( 1, min( 3000, $this->settings->int( 'lottery_limit_ip_minute' ) ) ),
			'campaign_second' => max( 1, min( 1000, $this->settings->int( 'lottery_limit_campaign_second' ) ) ),
			'global_second'   => max( 1, min( 2000, $this->settings->int( 'lottery_limit_global_second' ) ) ),
			'concurrency'     => max( 1, min( 500, $this->settings->int( 'lottery_limit_concurrency' ) ) ),
			'lease_ttl_ms'    => max( 5000, min( 60000, 5000 ) ),
		);
	}

	/**
	 * Admission Lua.
	 *
	 * @return string
	 */
	private function lua_admit(): string {
		return <<<'LUA'
if redis.call('EXISTS', KEYS[1]) == 1 then
  return {0, 'circuit_open', redis.call('PTTL', KEYS[1])}
end
local now = tonumber(ARGV[1])
local lease_ttl = tonumber(ARGV[2])
local member = ARGV[3]
redis.call('ZREMRANGEBYSCORE', KEYS[2], '-inf', now)
local existing = redis.call('ZSCORE', KEYS[2], member)
if existing then
  redis.call('ZADD', KEYS[2], now + lease_ttl, member)
  redis.call('PEXPIRE', KEYS[2], lease_ttl * 2)
  return {1, 'replay', lease_ttl}
end
if redis.call('ZCARD', KEYS[2]) >= tonumber(ARGV[4]) then
  return {0, 'concurrency', lease_ttl}
end
for i = 3, 7 do
  local current = tonumber(redis.call('GET', KEYS[i]) or '0')
  local limit = tonumber(ARGV[5 + ((i - 3) * 3)])
  if current >= limit then
    return {0, ARGV[6 + ((i - 3) * 3)], redis.call('PTTL', KEYS[i])}
  end
end
for i = 3, 7 do
  local ttl = tonumber(ARGV[7 + ((i - 3) * 3)])
  local value = redis.call('INCR', KEYS[i])
  if value == 1 then redis.call('PEXPIRE', KEYS[i], ttl) end
end
redis.call('ZADD', KEYS[2], now + lease_ttl, member)
redis.call('PEXPIRE', KEYS[2], lease_ttl * 2)
return {1, 'admitted', lease_ttl}
LUA;
	}

	/**
	 * Database-failure breaker Lua.
	 *
	 * @return string
	 */
	private function lua_failure(): string {
		return <<<'LUA'
local n = redis.call('INCR', KEYS[1])
if n == 1 then redis.call('PEXPIRE', KEYS[1], ARGV[1]) end
if n >= tonumber(ARGV[2]) then
  redis.call('SET', KEYS[2], '1', 'PX', ARGV[3])
end
return n
LUA;
	}
}
