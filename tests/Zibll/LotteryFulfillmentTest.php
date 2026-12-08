<?php
/**
 * Fulfillment queue: the row decisions the page renders.
 *
 * The page itself is covered by the page contract test; what matters here is
 * that a row never offers an action the state machine would reject, and that a
 * physical row is never offered "ship" before the winner has answered.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Fulfillment_Service;

/**
 * Pure decisions of the fulfillment service.
 */
final class LotteryFulfillmentTest extends TestCase {

	/**
	 * Physical rows: nothing to do until the claim arrives, then ship, then sign.
	 *
	 * @return void
	 */
	public function test_physical_rows_offer_actions_in_order(): void {
		$this->assertSame( array( 'cancel' ), Fulfillment_Service::actions( 'physical', 'pending_claim', false ) );
		$this->assertSame( array( 'detail', 'ship', 'cancel' ), Fulfillment_Service::actions( 'physical', 'claim_submitted', true ) );
		$this->assertSame( array( 'detail', 'complete', 'cancel' ), Fulfillment_Service::actions( 'physical', 'shipped', true ) );
		$this->assertSame( array( 'detail' ), Fulfillment_Service::actions( 'physical', 'fulfilled', true ) );
		$this->assertSame( array( 'detail' ), Fulfillment_Service::actions( 'physical', 'cancelled', true ) );
	}

	/**
	 * A claim-less row may never be shipped, whatever its status says.
	 *
	 * @return void
	 */
	public function test_ship_requires_a_claim(): void {
		$this->assertSame( array( 'cancel' ), Fulfillment_Service::actions( 'physical', 'claim_submitted', false ) );
	}

	/**
	 * Virtual rows are handed over instead of shipped.
	 *
	 * @return void
	 */
	public function test_virtual_rows_are_delivered(): void {
		$this->assertSame( array( 'cancel' ), Fulfillment_Service::actions( 'virtual', 'manual_pending', false ) );
		$this->assertSame( array( 'detail', 'deliver', 'cancel' ), Fulfillment_Service::actions( 'virtual', 'claim_submitted', true ) );
		$this->assertNotContains( 'ship', Fulfillment_Service::actions( 'virtual', 'claim_submitted', true ) );
	}

	/**
	 * Waiting buckets drive the "who owes the next step" column.
	 *
	 * @return void
	 */
	public function test_waiting_buckets(): void {
		$this->assertSame( 'user', Fulfillment_Service::waiting( 'pending_claim' ) );
		$this->assertSame( 'user', Fulfillment_Service::waiting( 'manual_pending' ) );
		$this->assertSame( 'admin', Fulfillment_Service::waiting( 'claim_submitted' ) );
		$this->assertSame( 'transit', Fulfillment_Service::waiting( 'shipped' ) );
		$this->assertSame( 'done', Fulfillment_Service::waiting( 'fulfilled' ) );
		$this->assertSame( 'closed', Fulfillment_Service::waiting( 'cancelled' ) );
	}

	/**
	 * The same status reads differently for a parcel and for an account.
	 *
	 * @return void
	 */
	public function test_status_copy_is_type_aware(): void {
		$this->assertSame( '待发货', Fulfillment_Service::status_label( 'physical', 'claim_submitted' ) );
		$this->assertSame( '待发放', Fulfillment_Service::status_label( 'virtual', 'claim_submitted' ) );
		$this->assertSame( '已发货', Fulfillment_Service::status_label( 'physical', 'shipped' ) );
		$this->assertSame( '已完成', Fulfillment_Service::status_label( 'virtual', 'fulfilled' ) );

		$this->assertSame( 'warning', Fulfillment_Service::status_tone( 'claim_submitted' ) );
		$this->assertSame( 'success', Fulfillment_Service::status_tone( 'fulfilled' ) );
		$this->assertSame( 'danger', Fulfillment_Service::status_tone( 'cancelled' ) );
	}

	/**
	 * Virtual prizes are delivered as a code, as a top-up, or as a note.
	 *
	 * @return void
	 */
	public function test_delivery_modes_have_copy(): void {
		$this->assertSame( '兑换码', Fulfillment_Service::delivery_label( 'code' ) );
		$this->assertSame( '代充', Fulfillment_Service::delivery_label( 'recharge' ) );
		$this->assertSame( '发放说明', Fulfillment_Service::delivery_label( 'note' ) );
		$this->assertSame( '', Fulfillment_Service::delivery_label( '' ) );
	}

	/**
	 * The queue only ever lists prizes that a human has to hand over.
	 *
	 * @return void
	 */
	public function test_queue_statuses(): void {
		$this->assertContains( 'claim_submitted', Fulfillment_Service::STATUSES );
		$this->assertContains( 'shipped', Fulfillment_Service::OPEN_STATUSES );
		$this->assertNotContains( 'fulfilled', Fulfillment_Service::OPEN_STATUSES );
	}
}
