<?php
/**
 * Applies settings and delegates to the budget repository.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Budgets;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;

/**
 * Daily hard budget for points and balance.
 */
final class Budget_Service {

	/**
	 * Budget repository.
	 *
	 * @var Budgets
	 */
	private Budgets $budgets;

	/**
	 * Settings repository.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Store dependencies only.
	 *
	 * @param Budgets  $budgets  Budget repository.
	 * @param Settings $settings Settings repository.
	 */
	public function __construct( Budgets $budgets, Settings $settings ) {
		$this->budgets  = $budgets;
		$this->settings = $settings;
		$this->budgets->configure(
			$this->settings->int( 'lottery_budget_lock_wait_ms' ),
			$this->settings->int( 'lottery_budget_busy_retry_ms' )
		);
	}

	/**
	 * Reserve one liability against today's limit.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $asset_type  points|balance.
	 * @param float  $amount      Liability.
	 * @param string|null $period Period key; defaults to today.
	 * @return array<int,array{shard:int,amount:string}>|false Parts, or false when exhausted.
	 */
	public function reserve( int $campaign_id, string $asset_type, float $amount, ?string $period = null ) {
		return $this->budgets->reserve(
			$campaign_id,
			$asset_type,
			$amount,
			$this->limit( $asset_type ),
			$period,
			$this->settings->int( 'lottery_budget_shards' )
		);
	}

	/**
	 * Convert a reservation into spent liability.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param string $asset_type  points|balance.
	 * @param float  $amount      Liability.
	 * @param string|null $period Period key; defaults to today.
	 * @param array<int,array{shard:int,amount:string}> $parts Parts returned by reserve().
	 * @return bool
	 */
	public function spend( int $campaign_id, string $asset_type, float $amount, ?string $period = null, array $parts = array() ): bool {
		return $this->budgets->spend( $campaign_id, $asset_type, $amount, $period, $parts );
	}

	/**
	 * Today's configured limit; 0 means "block", not unlimited.
	 *
	 * @param string $asset_type points|balance.
	 * @return float
	 */
	public function limit( string $asset_type ): float {
		return 'balance' === $asset_type
			? $this->settings->float( 'lottery_budget_daily_balance' )
			: $this->settings->float( 'lottery_budget_daily_points' );
	}
}
