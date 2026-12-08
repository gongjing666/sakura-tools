<?php
/**
 * Daily per-asset budget counters.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Repositories;

use RuntimeException;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Budget_Busy_Exception;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;

/**
 * Reserves and spends hard daily budgets with sharded conditional updates.
 */
final class Budgets {

	/**
	 * Default per-shard short lock wait, in milliseconds.
	 */
	private const DEFAULT_LOCK_WAIT_MS = 200;

	/**
	 * Default suggested retry delay when every shard is briefly busy.
	 */
	private const DEFAULT_BUSY_RETRY_MS = 50;

	/**
	 * Database contract.
	 *
	 * @var Db
	 */
	private Db $db;

	/**
	 * Table gateway.
	 *
	 * @var Schema
	 */
	private Schema $schema;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Per-shard lock wait in milliseconds.
	 *
	 * @var int
	 */
	private int $lock_wait_ms = self::DEFAULT_LOCK_WAIT_MS;

	/**
	 * Retry hint in milliseconds.
	 *
	 * @var int
	 */
	private int $busy_retry_ms = self::DEFAULT_BUSY_RETRY_MS;

	/**
	 * Store dependencies only.
	 *
	 * @param Db     $db     Database contract.
	 * @param Schema $schema Table gateway.
	 * @param Clock  $clock  Clock.
	 */
	public function __construct( Db $db, Schema $schema, Clock $clock ) {
		$this->db     = $db;
		$this->schema = $schema;
		$this->clock  = $clock;
	}

	/**
	 * Apply admin-tunable runtime waits.
	 *
	 * @param int $lock_wait_ms  Per-shard GET_LOCK wait.
	 * @param int $busy_retry_ms Retry hint when every shard is busy.
	 * @return void
	 */
	public function configure( int $lock_wait_ms, int $busy_retry_ms ): void {
		$this->lock_wait_ms  = max( 0, min( 3000, $lock_wait_ms ) );
		$this->busy_retry_ms = max( 10, min( 5000, $busy_retry_ms ) );
	}

	/**
	 * Reserve liability for one asset type. 0 limit means "block", not "unlimited".
	 *
	 * Returns parts (shard + amount) so a large prize can span several shards.
	 * Returns false when the total limit is exhausted, and throws
	 * Budget_Busy_Exception when every candidate shard was briefly locked.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $asset_type  points|balance.
	 * @param float  $amount      Liability.
	 * @param float  $limit       Daily limit.
	 * @param string|null $period Period key (Y-m-d); defaults to today.
	 * @param int|null $shards Number of shards; defaults to the schema default.
	 * @return array<int,array{shard:int,amount:string}>|false
	 * @throws RuntimeException When a counter cannot be initialized.
	 * @throws Budget_Busy_Exception When all candidate shards are briefly locked.
	 */
	public function reserve( int $campaign_id, string $asset_type, float $amount, float $limit, ?string $period = null, ?int $shards = null ) {
		if ( ! in_array( $asset_type, array( 'points', 'balance' ), true ) ) {
			return array();
		}
		$amount = $this->decimal( $amount, $asset_type );
		$limit  = $this->decimal( $limit, $asset_type );
		if ( '0.00' === $amount ) {
			return array();
		}
		if ( '0.00' === $limit ) {
			return false;
		}

		$period = null !== $period ? $period : $this->clock->today();
		$shards = $this->period_shards( $campaign_id, $period, $asset_type, max( 1, min( 32, $shards ?? Schema::BUDGET_SHARDS ) ) );

		if ( $this->legacy_row( $campaign_id, $period, $asset_type, (float) $limit, $shards ) ) {
			return $this->reserve_single( $campaign_id, $asset_type, (float) $amount, (float) $limit, $period );
		}

		return $this->reserve_sharded( $campaign_id, $asset_type, (float) $amount, (float) $limit, $period, $shards );
	}

	/**
	 * Convert reserved parts into spent liability on their shards.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $asset_type  points|balance.
	 * @param float  $amount      Liability.
	 * @param string|null $period Period key (Y-m-d); defaults to today.
	 * @param array<int,array{shard:int,amount:string}> $parts Parts from reserve().
	 * @return bool
	 */
	public function spend( int $campaign_id, string $asset_type, float $amount, ?string $period = null, array $parts = array() ): bool {
		if ( ! in_array( $asset_type, array( 'points', 'balance' ), true ) ) {
			return true;
		}
		$amount = $this->decimal( $amount, $asset_type );
		if ( '0.00' === $amount ) {
			return true;
		}
		if ( ! $parts ) {
			$parts = array( array( 'shard' => 0, 'amount' => $amount ) );
		}

		$table  = $this->schema->table( 'budget_counters' );
		$period = null !== $period ? $period : $this->clock->today();

		foreach ( $parts as $part ) {
			$shard  = max( 0, (int) ( $part['shard'] ?? 0 ) );
			$value  = $this->decimal( (float) ( $part['amount'] ?? 0 ), $asset_type );
			if ( '0.00' === $value ) {
				continue;
			}
			$changed = $this->db->query(
				$this->db->prepare(
					"UPDATE {$table} SET reserved=reserved-CAST(%s AS DECIMAL(20,2)),spent=spent+CAST(%s AS DECIMAL(20,2)),lock_version=lock_version+1,updated_at=%s WHERE campaign_id=%d AND period_key=%s AND asset_type=%s AND shard=%d AND reserved>=CAST(%s AS DECIMAL(20,2))",
					$value,
					$value,
					$this->clock->now(),
					$campaign_id,
					$period,
					$asset_type,
					$shard,
					$value
				)
			);
			if ( 1 !== $changed ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Reserve from one legacy full-limit row.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $asset_type  points|balance.
	 * @param float  $amount      Amount.
	 * @param float  $limit       Full limit.
	 * @param string $period      Period.
	 * @return array<int,array{shard:int,amount:string}>|false
	 */
	private function reserve_single( int $campaign_id, string $asset_type, float $amount, float $limit, string $period ) {
		$table = $this->schema->table( 'budget_counters' );
		$lock  = $this->lock_name( $campaign_id, $period, $asset_type, 0 );
		if ( ! $this->acquire( $lock ) ) {
			throw new Budget_Busy_Exception( $this->busy_retry_ms ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is fixed and translated inside the exception.
		}

		try {
			$changed = $this->update_reserved( $table, $campaign_id, $period, $asset_type, 0, $amount, $limit );
			if ( false === $changed ) {
				throw new RuntimeException( __( '无法预占奖励预算。', 'sakura-imgopt' ) );
			}

			return 1 === $changed
				? array( array( 'shard' => 0, 'amount' => $this->decimal( $amount, $asset_type ) ) )
				: false;
		} finally {
			$this->release( $lock );
		}
	}

	/**
	 * Reserve from sharded counters, splitting a large amount across shards.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $asset_type  points|balance.
	 * @param float  $amount      Amount.
	 * @param float  $limit       Total daily limit.
	 * @param string $period      Period.
	 * @param int    $shards      Shard count.
	 * @return array<int,array{shard:int,amount:string}>|false
	 */
	private function reserve_sharded( int $campaign_id, string $asset_type, float $amount, float $limit, string $period, int $shards ) {
		$quotas    = $this->quotas( $limit, $asset_type, $shards );
		$order     = range( 0, $shards - 1 );
		shuffle( $order );
		$remaining = $amount;
		$busy      = false;
		$parts     = array();
		$table     = $this->schema->table( 'budget_counters' );

		foreach ( $order as $shard ) {
			if ( $remaining <= 0 ) {
				break;
			}

			$lock = $this->lock_name( $campaign_id, $period, $asset_type, $shard );
			if ( ! $this->acquire( $lock ) ) {
				$busy = true;
				continue;
			}

			try {
				$quota   = (float) $quotas[ $shard ];
				$started = $this->insert_counter( $table, $campaign_id, $period, $asset_type, $shard, $quota );
				if ( false === $started ) {
					throw new RuntimeException( __( '无法初始化奖励预算。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller converts it to a WP_Error.
				}

				$row      = $this->db->get_row(
					$this->db->prepare(
						"SELECT reserved,spent FROM {$table} WHERE campaign_id=%d AND period_key=%s AND asset_type=%s AND shard=%d LIMIT 1",
						$campaign_id,
						$period,
						$asset_type,
						$shard
					)
				);
				$capacity = $quota - ( $row ? (float) $row->reserved + (float) $row->spent : 0.0 );
				$take     = min( $remaining, max( 0.0, $capacity ) );
				if ( $take <= 0 ) {
					continue;
				}

				$changed = $this->update_reserved( $table, $campaign_id, $period, $asset_type, $shard, $take, $quota );
				if ( false === $changed ) {
					throw new RuntimeException( __( '无法预占奖励预算。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller converts it to a WP_Error.
				}
				if ( 1 === $changed ) {
					$parts[]   = array( 'shard' => $shard, 'amount' => $this->decimal( $take, $asset_type ) );
					$remaining = round( $remaining - $take, 2 );
				}
			} finally {
				$this->release( $lock );
			}
		}

		if ( $remaining > 0 ) {
			if ( $busy ) {
				throw new Budget_Busy_Exception( $this->busy_retry_ms ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message is fixed and translated inside the exception.
			}

			return false;
		}

		return $parts;
	}

	/**
	 * Insert a missing shard row without changing an existing one.
	 *
	 * One row at a time avoids a multi-row INSERT IGNORE taking gap locks
	 * across every shard while other draws are updating them.
	 *
	 * @param string $table       Table.
	 * @param int    $campaign_id Campaign.
	 * @param string $period      Period.
	 * @param string $asset_type  Asset.
	 * @param int    $shard       Shard.
	 * @param float  $limit       Shard quota.
	 * @return int|false
	 */
	private function insert_counter( string $table, int $campaign_id, string $period, string $asset_type, int $shard, float $limit ) {
		return $this->db->query(
			$this->db->prepare(
				"INSERT IGNORE INTO {$table} (campaign_id,period_key,asset_type,shard,budget_limit,reserved,spent,released,lock_version,updated_at) VALUES (%d,%s,%s,%d,CAST(%s AS DECIMAL(20,2)),0,0,0,0,%s)",
				$campaign_id,
				$period,
				$asset_type,
				$shard,
				$this->decimal( $limit, $asset_type ),
				$this->clock->now()
			)
		);
	}

	/**
	 * Conditional increment of one shard.
	 *
	 * @param string $table       Table.
	 * @param int    $campaign_id Campaign.
	 * @param string $period      Period.
	 * @param string $asset_type  Asset.
	 * @param int    $shard       Shard.
	 * @param float  $amount      Amount.
	 * @param float  $quota       Shard quota.
	 * @return int|false
	 */
	private function update_reserved( string $table, int $campaign_id, string $period, string $asset_type, int $shard, float $amount, float $quota ) {
		return $this->db->query(
			$this->db->prepare(
				"UPDATE {$table} SET budget_limit=CAST(%s AS DECIMAL(20,2)),reserved=reserved+CAST(%s AS DECIMAL(20,2)),lock_version=lock_version+1,updated_at=%s WHERE campaign_id=%d AND period_key=%s AND asset_type=%s AND shard=%d AND reserved+spent+CAST(%s AS DECIMAL(20,2))<=CAST(%s AS DECIMAL(20,2))",
				$this->decimal( $quota, $asset_type ),
				$this->decimal( $amount, $asset_type ),
				$this->clock->now(),
				$campaign_id,
				$period,
				$asset_type,
				$shard,
				$this->decimal( $amount, $asset_type ),
				$this->decimal( $quota, $asset_type )
			)
		);
	}

	/**
	 * Whether this period still has only the pre-shard single counter row.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $period      Period.
	 * @param string $asset_type  Asset.
	 * @param float  $limit       Total daily limit.
	 * @param int    $shards      Shard count.
	 * @return bool
	 */
	private function legacy_row( int $campaign_id, string $period, string $asset_type, float $limit, int $shards ): bool {
		$table  = $this->schema->table( 'budget_counters' );
		$limit0 = $this->db->get_var(
			$this->db->prepare(
				"SELECT budget_limit FROM {$table} WHERE campaign_id=%d AND period_key=%s AND asset_type=%s AND shard=0 LIMIT 1",
				$campaign_id,
				$period,
				$asset_type
			)
		);
		if ( null === $limit0 ) {
			return false;
		}

		$has_shard = $this->db->get_var(
			$this->db->prepare(
				"SELECT 1 FROM {$table} WHERE campaign_id=%d AND period_key=%s AND asset_type=%s AND shard>0 LIMIT 1",
				$campaign_id,
				$period,
				$asset_type
			)
		);
		if ( '1' === (string) $has_shard ) {
			return false;
		}

		// A pre-shard row carries the full limit; a sharded shard 0 carries
		// only its 1/N quota.
		$quota0 = $this->quotas( $limit, $asset_type, $shards )[0];

		return (float) $limit0 > (float) $quota0 + 0.01;
	}

	/**
	 * Split a total limit into exact cents across shards.
	 *
	 * @param float  $limit      Total limit.
	 * @param string $asset_type points|balance.
	 * @param int    $shards     Shard count.
	 * @return array<int,float>
	 */
	private function quotas( float $limit, string $asset_type, int $shards ): array {
		$units = 'points' === $asset_type ? max( 0, (int) floor( $limit ) ) : max( 0, (int) round( $limit * 100 ) );
		$base  = intdiv( $units, $shards );
		$rem   = $units % $shards;
		$out   = array();
		for ( $i = 0; $i < $shards; $i++ ) {
			$value     = $base + ( $i < $rem ? 1 : 0 );
			$out[ $i ] = 'points' === $asset_type ? $value : $value / 100;
		}

		return $out;
	}

	/**
	 * Resolve and persist the shard count for one period/asset.
	 *
	 * The first reservation fixes the count for that period. Changing the
	 * admin setting therefore affects the next period, not an in-flight day
	 * with a different quota layout.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $period      Period.
	 * @param string $asset_type  Asset.
	 * @param int    $requested   Configured count for a fresh period.
	 * @return int
	 */
	private function period_shards( int $campaign_id, string $period, string $asset_type, int $requested ): int {
		$key    = 'sakura_lottery_budget_shards_' . $campaign_id . '_' . md5( $period . '|' . $asset_type );
		$stored = (int) get_option( $key, 0 );
		if ( $stored >= 1 ) {
			return max( 1, min( 32, $stored ) );
		}

		$table    = $this->schema->table( 'budget_counters' );
		$has_rows = $this->db->get_var(
			$this->db->prepare(
				"SELECT 1 FROM {$table} WHERE campaign_id=%d AND period_key=%s AND asset_type=%s LIMIT 1",
				$campaign_id,
				$period,
				$asset_type
			)
		);

		// Existing rows from before this setting existed used the old default.
		$value = '1' === (string) $has_rows ? Schema::BUDGET_SHARDS : $requested;
		if ( function_exists( 'add_option' ) ) {
			add_option( $key, $value, '', false );
		}
		$stored = (int) get_option( $key, $value );

		return max( 1, min( 32, $stored >= 1 ? $stored : $value ) );
	}

	/**
	 * GET_LOCK timeout in seconds, preserving the configured milliseconds.
	 *
	 * @return string
	 */
	private function lock_wait_seconds(): string {
		return number_format( $this->lock_wait_ms / 1000, 3, '.', '' );
	}

	/**
	 * Acquire one short-lived per-shard queue lock.
	 *
	 * @param string $lock Lock name.
	 * @return bool
	 */
	private function acquire( string $lock ): bool {
		return '1' === (string) $this->db->get_var(
			$this->db->prepare( 'SELECT GET_LOCK(%s,%s)', $lock, $this->lock_wait_seconds() )
		);
	}

	/**
	 * Release one queue lock.
	 *
	 * @param string $lock Lock name.
	 * @return void
	 */
	private function release( string $lock ): void {
		$this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}

	/**
	 * Connection-scoped named lock for one campaign/period/asset/shard.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $period      Period key.
	 * @param string $asset_type  points|balance.
	 * @param int    $shard       Shard index.
	 * @return string
	 */
	private function lock_name( int $campaign_id, string $period, string $asset_type, int $shard ): string {
		return 'sakura_lottery_budget_' . md5( $campaign_id . '|' . $period . '|' . $asset_type . '|' . $shard );
	}

	/**
	 * Normalize a value for SQL without passing binary floats.
	 *
	 * @param float  $value      Value.
	 * @param string $asset_type points|balance.
	 * @return string
	 */
	private function decimal( float $value, string $asset_type ): string {
		if ( ! is_finite( $value ) || $value < 0 ) {
			return '0.00';
		}
		if ( 'points' === $asset_type ) {
			return number_format( (float) (int) floor( $value ), 2, '.', '' );
		}

		return number_format( round( $value, 2 ), 2, '.', '' );
	}
}
