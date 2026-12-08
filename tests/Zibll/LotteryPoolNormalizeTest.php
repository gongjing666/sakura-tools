<?php
/**
 * Pool draft normalization: card bindings, stock and per-type fields.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Pool_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Theme_Assets;

/**
 * Theme asset double with one bindable batch.
 */
final class PoolNormalizeFakeAssets implements Theme_Assets {

	/**
	 * Points.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public function points( int $user_id ): int {
		return 0;
	}

	/**
	 * Balance.
	 *
	 * @param int $user_id User ID.
	 * @return float
	 */
	public function balance( int $user_id ): float {
		return 0.0;
	}

	/**
	 * Asset change.
	 *
	 * @param int    $user_id   User ID.
	 * @param string $type      Type.
	 * @param float  $value     Value.
	 * @param string $order_num Order number.
	 * @param string $label     Label.
	 * @param string $desc      Description.
	 * @return bool
	 */
	public function update( int $user_id, string $type, float $value, string $order_num, string $label, string $desc ): bool {
		return true;
	}

	/**
	 * Card table.
	 *
	 * @return string
	 */
	public function card_table(): string {
		return 'wp_zibpay_card_password';
	}

	/**
	 * Counts.
	 *
	 * @param string            $type    Type.
	 * @param array<int,string> $sources Keys.
	 * @return array<string,int>
	 */
	public function card_counts( string $type, array $sources ): array {
		return array( 'choujiang-jifen' => 19 );
	}

	/**
	 * One live batch.
	 *
	 * @return array<int,array{type:string,key:string,available:int,total:int}>
	 */
	public function card_batches(): array {
		return array(
			array( 'type' => 'points_exchange', 'key' => 'choujiang-jifen', 'available' => 19, 'total' => 20 ),
		);
	}

	/**
	 * Invalidate.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function invalidate( int $user_id ): void {
	}
}

/**
 * Draft normalization contracts that keep the card inventory honest.
 */
final class LotteryPoolNormalizeTest extends TestCase {

	/**
	 * Service with only the asset dependency normalize() reaches.
	 *
	 * @return Pool_Service
	 */
	private function service(): Pool_Service {
		$service = ( new ReflectionClass( Pool_Service::class ) )->newInstanceWithoutConstructor();
		$deps    = new ReflectionProperty( Pool_Service::class, 'deps' );
		$deps->setAccessible( true );
		$deps->setValue( $service, array( 'assets' => new PoolNormalizeFakeAssets() ) );

		return $service;
	}

	/**
	 * Run private normalize() over a draft.
	 *
	 * @param Pool_Service $service Service.
	 * @param array        $items   Draft items.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private function normalize( Pool_Service $service, array $items ) {
		$method = new ReflectionMethod( Pool_Service::class, 'normalize' );
		$method->setAccessible( true );

		return $method->invoke( $service, 'shared', $items );
	}

	/**
	 * One card row with a valid theme batch.
	 *
	 * @param string $type Card type.
	 * @param string $key  Batch key.
	 * @return array<string,mixed>
	 */
	private function card_item( string $type = 'points_exchange', string $key = 'choujiang-jifen' ): array {
		return array(
			'id'           => 0,
			'name'         => '卡密奖品',
			'prize_type'   => 'zib_card_pass',
			'prize_value'  => 50,
			'weight'       => 10,
			'per_user_limit' => 0,
			'sort_order'   => 0,
			'status'       => 1,
			'audience'     => 'both',
			'stock_total'  => 5,
			'stock_remaining' => 4,
			'card_type'    => $type,
			'inventory_key' => $key,
		);
	}

	/**
	 * A card row owns no plugin stock and keeps its batch in the payload.
	 *
	 * @return void
	 */
	public function test_card_rows_force_unlimited_plugin_stock_and_keep_the_binding(): void {
		$out = $this->normalize( $this->service(), array( $this->card_item() ) );

		$this->assertIsArray( $out );
		$this->assertSame( -1, $out[0]['stock_total'] );
		$this->assertSame( -1, $out[0]['stock_remaining'] );
		$this->assertSame( 0.0, $out[0]['prize_value'] );

		$fulfillment = json_decode( $out[0]['fulfillment_json'], true );
		$this->assertSame( 'points_exchange', $fulfillment['payload']['card_type'] );
		$this->assertSame( 'choujiang-jifen', $fulfillment['payload']['inventory_key'] );
		$this->assertArrayNotHasKey( 'allow_repeat', $fulfillment );
	}

	/**
	 * A card row without a theme batch is rejected.
	 *
	 * @return void
	 */
	public function test_card_rows_require_a_batch(): void {
		$item = $this->card_item();
		unset( $item['card_type'], $item['inventory_key'] );

		$out = $this->normalize( $this->service(), array( $item ) );

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'pool_item_card_stock', $out->get_error_code() );
	}

	/**
	 * The same theme batch can only back one pool item.
	 *
	 * @return void
	 */
	public function test_duplicate_batches_are_rejected(): void {
		$second       = $this->card_item();
		$second['name'] = '第二个卡密奖品';

		$out = $this->normalize( $this->service(), array( $this->card_item(), $second ) );

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'pool_item_card_stock_duplicate', $out->get_error_code() );
	}

	/**
	 * Splitting one batch into wheel-only and scratch-only prizes is forbidden.
	 *
	 * @return void
	 */
	public function test_duplicate_batches_are_rejected_even_when_audiences_differ(): void {
		$wheel              = $this->card_item();
		$wheel['name']      = '轮盘卡密';
		$wheel['audience']  = 'wheel';
		$scratch            = $this->card_item();
		$scratch['name']    = '刮刮乐卡密';
		$scratch['audience'] = 'scratch';

		$out = $this->normalize( $this->service(), array( $wheel, $scratch ) );

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'pool_item_card_stock_duplicate', $out->get_error_code() );
	}

	/**
	 * Value belongs to points/balance; instructions belong to virtual.
	 *
	 * @return void
	 */
	public function test_value_and_instructions_are_scoped_by_type(): void {
		$points = array(
			'name'        => '积分',
			'prize_type'  => 'points',
			'prize_value' => 10.6,
			'weight'      => 1,
			'status'      => 1,
		);
		$virtual = array(
			'name'                 => '虚拟',
			'prize_type'           => 'virtual',
			'prize_value'          => 99,
			'weight'               => 1,
			'status'               => 1,
			'stock_total'          => 5,
			'virtual_instructions' => '联系客服',
		);
		$physical = array(
			'name'                 => '实物',
			'prize_type'           => 'physical',
			'prize_value'          => 88,
			'weight'               => 1,
			'status'               => 1,
			'stock_total'          => 3,
			'virtual_instructions' => '不应对实物生效',
		);

		$out = $this->normalize( $this->service(), array( $points, $virtual, $physical ) );

		$this->assertIsArray( $out );
		$this->assertSame( 11.0, $out[0]['prize_value'] );
		$this->assertSame( 0.0, $out[1]['prize_value'] );
		$this->assertSame( 0.0, $out[2]['prize_value'] );

		$virtual_payload  = json_decode( $out[1]['fulfillment_json'], true )['payload'];
		$physical_payload = json_decode( $out[2]['fulfillment_json'], true )['payload'];
		$this->assertSame( '联系客服', $virtual_payload['instructions'] );
		$this->assertArrayNotHasKey( 'instructions', $physical_payload );
	}

	/**
	 * Run private reconcile_stock() for one item/row pair.
	 *
	 * @param array  $item Item.
	 * @param object $row  Row.
	 * @return array|WP_Error
	 */
	private function reconcile( array $item, object $row ) {
		$method = new ReflectionMethod( Pool_Service::class, 'reconcile_stock' );
		$method->setAccessible( true );

		return $method->invoke( ( new ReflectionClass( Pool_Service::class ) )->newInstanceWithoutConstructor(), $item, $row );
	}

	/**
	 * Changing 投放数量 keeps the issued count instead of carrying 99 over.
	 *
	 * @return void
	 */
	public function test_reconcile_stock_keeps_the_issued_count(): void {
		$item = array( 'name' => 'QQ SVIP 一个月', 'prize_type' => 'virtual', 'stock_total' => 10 );
		$row  = (object) array( 'stock_total' => 100, 'stock_remaining' => 99 );

		$out = $this->reconcile( $item, $row );

		$this->assertIsArray( $out );
		$this->assertSame( 9, $out['stock_remaining'] );
	}

	/**
	 * A new total below the issued count is rejected with a clear error.
	 *
	 * @return void
	 */
	public function test_reconcile_stock_rejects_a_total_below_issued(): void {
		$item = array( 'name' => 'QQ SVIP 一个月', 'prize_type' => 'virtual', 'stock_total' => 0 );
		$row  = (object) array( 'stock_total' => 100, 'stock_remaining' => 99 );

		$out = $this->reconcile( $item, $row );

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'pool_item_stock_below_issued', $out->get_error_code() );
	}

	/**
	 * Unlimited and non-stock rows keep their -1 pair.
	 *
	 * @return void
	 */
	public function test_reconcile_stock_handles_unlimited_and_non_stock_rows(): void {
		$unlimited = $this->reconcile(
			array( 'name' => '虚拟', 'prize_type' => 'virtual', 'stock_total' => -1 ),
			(object) array( 'stock_total' => 100, 'stock_remaining' => 99 )
		);
		$this->assertSame( -1, $unlimited['stock_remaining'] );

		$card = $this->reconcile(
			array( 'name' => '卡密', 'prize_type' => 'zib_card_pass', 'stock_total' => 10 ),
			(object) array( 'stock_total' => 10, 'stock_remaining' => 10 )
		);
		$this->assertSame( -1, $card['stock_total'] );
		$this->assertSame( -1, $card['stock_remaining'] );
	}

	/**
	 * Run private binding_conflict() over a draft and foreign rows.
	 *
	 * @param array $items   Draft.
	 * @param array $foreign Foreign rows.
	 * @return array|null
	 */
	private function binding_conflict( array $items, array $foreign ): ?array {
		$method = new ReflectionMethod( Pool_Service::class, 'binding_conflict' );
		$method->setAccessible( true );

		return $method->invoke( ( new ReflectionClass( Pool_Service::class ) )->newInstanceWithoutConstructor(), $items, $foreign );
	}

	/**
	 * A batch bound by another pool blocks the draft, even for the other game.
	 *
	 * @return void
	 */
	public function test_cross_pool_binding_is_detected(): void {
		$items  = array(
			array(
				'name'             => '刮刮乐卡密',
				'fulfillment_json' => (string) wp_json_encode( array( 'payload' => array( 'card_type' => 'points_exchange', 'inventory_key' => 'choujiang-jifen' ) ) ),
			),
		);
		$foreign = array(
			(object) array(
				'name'             => '轮盘卡密',
				'pool_game'        => 'wheel',
				'fulfillment_json' => (string) wp_json_encode( array( 'payload' => array( 'card_type' => 'points_exchange', 'inventory_key' => 'choujiang-jifen' ) ) ),
			),
		);

		$conflict = $this->binding_conflict( $items, $foreign );

		$this->assertSame( 'points_exchange / choujiang-jifen', $conflict['key'] ?? null );
		$this->assertSame( '轮盘卡密', $conflict['owner'] ?? null );
	}

	/**
	 * Different batches do not conflict.
	 *
	 * @return void
	 */
	public function test_different_batches_do_not_conflict(): void {
		$items  = array(
			array(
				'name'             => '刮刮乐卡密',
				'fulfillment_json' => (string) wp_json_encode( array( 'payload' => array( 'card_type' => 'points_exchange', 'inventory_key' => 'choujiang-jifen' ) ) ),
			),
		);
		$foreign = array(
			(object) array(
				'name'             => '轮盘优惠码',
				'pool_game'        => 'wheel',
				'fulfillment_json' => (string) wp_json_encode( array( 'payload' => array( 'card_type' => 'coupon', 'inventory_key' => 'lucky-9' ) ) ),
			),
		);

		$this->assertNull( $this->binding_conflict( $items, $foreign ) );
	}

	/**
	 * Legacy allow_repeat=false turns into per_user_limit=1 exactly once.
	 *
	 * @return void
	 */
	public function test_legacy_repeat_flag_migrates_to_the_per_user_limit(): void {
		$item = array(
			'name'             => '旧奖品',
			'prize_type'       => 'points',
			'prize_value'      => 5,
			'weight'           => 1,
			'status'           => 1,
			'per_user_limit'   => 0,
			'fulfillment_json' => (string) wp_json_encode( array( 'payload' => array(), 'allow_repeat' => false ) ),
		);

		$out = $this->normalize( $this->service(), array( $item ) );

		$this->assertIsArray( $out );
		$this->assertSame( 1, $out[0]['per_user_limit'] );
		$this->assertArrayNotHasKey( 'allow_repeat', json_decode( $out[0]['fulfillment_json'], true ) );
	}

	/**
	 * Batch ids are positive, unique and bounded.
	 *
	 * @return void
	 */
	public function test_batch_ids_are_positive_unique_and_capped(): void {
		self::assertSame( array( 3, 5 ), Pool_Service::normalize_ids( array( '3', 3, -1, 0, 5, 'abc' ) ) );

		$many = Pool_Service::normalize_ids( range( 1, 150 ) );
		self::assertCount( Pool_Service::MAX_BATCH, $many );
		self::assertSame( 1, $many[0] );
		self::assertSame( Pool_Service::MAX_BATCH, $many[ count( $many ) - 1 ] );
	}
}
