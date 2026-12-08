<?php
/**
 * Theme asset contract.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * The only seam through which the lottery touches zibll money and card stock.
 */
interface Theme_Assets {

	/**
	 * User points.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public function points( int $user_id ): int;

	/**
	 * User balance in yuan.
	 *
	 * @param int $user_id User ID.
	 * @return float
	 */
	public function balance( int $user_id ): float;

	/**
	 * Apply a signed asset change.
	 *
	 * @param int    $user_id   User ID.
	 * @param string $type      points|balance.
	 * @param float  $value     Signed amount.
	 * @param string $order_num Deterministic order number.
	 * @param string $label     Theme record label.
	 * @param string $desc      Description.
	 * @return bool
	 */
	public function update( int $user_id, string $type, float $value, string $order_num, string $label, string $desc ): bool;

	/**
	 * Theme card password table.
	 *
	 * @return string
	 */
	public function card_table(): string;

	/**
	 * Count unclaimed cards per inventory key for one card type.
	 *
	 * @param string             $type    Card type.
	 * @param array<int,string>  $sources Inventory keys.
	 * @return array<string,int>
	 */
	public function card_counts( string $type, array $sources ): array;

	/**
	 * Every card batch the theme created, including batches with no cards left.
	 *
	 * Delivery markers (`<key>_shipped_…`) are folded back into their source
	 * batch, so an exhausted batch stays selectable while its prize is edited.
	 * `available` counts `status='0'` rows; `total` counts every row in the batch.
	 *
	 * @return array<int,array{type:string,key:string,available:int,total:int}>
	 */
	public function card_batches(): array;

	/**
	 * Drop caches the theme's asset writers touch.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function invalidate( int $user_id ): void;
}
