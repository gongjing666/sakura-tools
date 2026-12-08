<?php
/**
 * Tests for the transactional settlement service.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Audit;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Budgets;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Daily;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Events;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Grants;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Prizes;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Requests;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Budget_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Grant_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Prize_Picker;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Rng_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Settlement_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Theme_Assets;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Transaction;

/**
 * Scripted database.
 */
final class SettlementFakeDb implements Db {

	/**
	 * Prepared queries.
	 *
	 * @var array<int,array{sql:string,args:array<int,mixed>}>
	 */
	public array $queries = array();

	/**
	 * get_row() queue.
	 *
	 * @var array<int,mixed>
	 */
	public array $rows = array();

	/**
	 * get_results() queue.
	 *
	 * @var array<int,array<int,object>>
	 */
	public array $results = array();

	/**
	 * get_var() queue.
	 *
	 * @var array<int,mixed>
	 */
	public array $vars = array();

	/**
	 * Write result.
	 *
	 * @var int|false
	 */
	public $writeResult = 1;

	/**
	 * Insert result.
	 *
	 * @var int|false
	 */
	public $insertResult = 1;

	/**
	 * Throw a database-style exception on insert.
	 *
	 * @var bool
	 */
	public bool $throwOnInsert = false;

	/**
	 * Inserts.
	 *
	 * @var array<int,array{table:string,data:array<string,mixed>}>
	 */
	public array $inserts = array();

	/**
	 * Updates.
	 *
	 * @var array<int,array{table:string,data:array<string,mixed>}>
	 */
	public array $updates = array();

	/**
	 * Prepare.
	 *
	 * @param string $query SQL.
	 * @param mixed  ...$args Args.
	 * @return string
	 */
	public function prepare( string $query, ...$args ): string {
		$this->queries[] = array( 'sql' => $query, 'args' => $args );

		return $query;
	}

	/**
	 * One scripted row.
	 *
	 * @param string $query SQL.
	 * @return object|null
	 */
	public function get_row( string $query ): ?object {
		if ( false !== strpos( $query, 'budget_counters' ) && false !== strpos( $query, 'reserved,spent' ) ) {
			return (object) array(
				'reserved' => '0.00',
				'spent'    => '0.00',
			);
		}
		$row = array_shift( $this->rows );

		return $row instanceof stdClass ? $row : null;
	}

	/**
	 * Scripted results.
	 *
	 * @param string $query SQL.
	 * @return array<int,object>
	 */
	public function get_results( string $query ): array {
		$rows = array_shift( $this->results );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Scripted scalar.
	 *
	 * @param string $query SQL.
	 * @return mixed
	 */
	public function get_var( string $query ) {
		if ( false !== strpos( $query, 'GET_LOCK' ) || false !== strpos( $query, 'RELEASE_LOCK' ) ) {
			return 1;
		}
		if ( false !== strpos( $query, 'budget_counters' ) && false !== strpos( $query, 'COUNT(*)' ) ) {
			return 8;
		}
		if ( false !== strpos( $query, 'budget_counters' ) && ( false !== strpos( $query, 'shard=0' ) || false !== strpos( $query, 'shard>0' ) ) ) {
			return null;
		}
		if ( false !== strpos( $query, 'budget_counters' ) && false !== strpos( $query, 'SELECT 1 FROM' ) ) {
			return 0;
		}

		return array_shift( $this->vars );
	}

	/**
	 * Write result.
	 *
	 * @param string $query SQL.
	 * @return int|false
	 */
	public function query( string $query ) {
		return $this->writeResult;
	}

	/**
	 * Record insert.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $data Data.
	 * @param array<int,string>   $format Formats.
	 * @return int|false
	 */
	public function insert( string $table, array $data, array $format = array() ) {
		if ( $this->throwOnInsert ) {
			throw new RuntimeException( 'SQLSTATE[HY000]: General error: table wp_sakura_lottery_events is broken' );
		}
		$this->inserts[] = array( 'table' => $table, 'data' => $data );

		return $this->insertResult;
	}

	/**
	 * Record update.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $data Data.
	 * @param array<string,mixed> $where Where.
	 * @param array<int,string>   $format Formats.
	 * @param array<int,string>   $where_format Where formats.
	 * @return int|false
	 */
	public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() ) {
		$this->updates[] = array( 'table' => $table, 'data' => $data );

		return $this->writeResult;
	}
}

/**
 * Fake theme assets.
 */
final class SettlementFakeAssets implements Theme_Assets {

	/**
	 * Theme card groups are irrelevant to settlement; the admin page is the only reader.
	 *
	 * @return array<int,array{type:string,key:string,available:int}>
	 */
	public function card_batches(): array {
		return array();
	}

	/**
	 * Current points/balance.
	 *
	 * @var array{points:int,balance:float}
	 */
	public array $wallet = array( 'points' => 100, 'balance' => 10.0 );

	/**
	 * Recorded updates.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $updates = array();

	/**
	 * Fail negative (charge) updates.
	 *
	 * @var bool
	 */
	public bool $fail_charge = false;

	/**
	 * Points.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public function points( int $user_id ): int {
		return (int) $this->wallet['points'];
	}

	/**
	 * Balance.
	 *
	 * @param int $user_id User ID.
	 * @return float
	 */
	public function balance( int $user_id ): float {
		return $this->wallet['balance'];
	}

	/**
	 * Apply change.
	 *
	 * @param int    $user_id User ID.
	 * @param string $type Type.
	 * @param float  $value Value.
	 * @param string $order_num Order number.
	 * @param string $label Label.
	 * @param string $desc Description.
	 * @return bool
	 */
	public function update( int $user_id, string $type, float $value, string $order_num, string $label, string $desc ): bool {
		if ( $value < 0 && $this->fail_charge ) {
			return false;
		}
		$this->updates[] = array( 'type' => $type, 'value' => $value, 'order_num' => $order_num );
		$this->wallet[ $type ] = 'points' === $type ? ( $this->wallet['points'] + (int) $value ) : ( $this->wallet['balance'] + $value );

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
	 * Card counts.
	 *
	 * @param string            $type Type.
	 * @param array<int,string> $sources Sources.
	 * @return array<string,int>
	 */
	public function card_counts( string $type, array $sources ): array {
		return array();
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
 * Transaction fake.
 */
final class SettlementFakeTransaction implements Transaction {

	/**
	 * Counters.
	 *
	 * @var array<string,int>
	 */
	public array $calls = array( 'begin' => 0, 'commit' => 0, 'rollback' => 0 );

	/**
	 * Begin.
	 *
	 * @return bool
	 */
	public function begin(): bool {
		++$this->calls['begin'];
		return true;
	}

	/**
	 * Commit.
	 *
	 * @return bool
	 */
	public function commit(): bool {
		++$this->calls['commit'];
		return true;
	}

	/**
	 * Rollback.
	 *
	 * @return bool
	 */
	public function rollback(): bool {
		++$this->calls['rollback'];
		return true;
	}
}

/**
 * Settlement contract tests.
 */
final class LotterySettlementTest extends TestCase {

	/**
	 * Pinned clock.
	 *
	 * @var LotterySettlementClock
	 */
	private LotterySettlementClock $clock;

	/**
	 * Schema.
	 *
	 * @var Schema
	 */
	private Schema $schema;

	/**
	 * Set up.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->clock  = new LotterySettlementClock();
		$this->schema = new Schema( 'wp_' );
		// The service checks information_schema in production; in this unit
		// suite there is no global $wpdb, so mark the engine guard as passed.
		$GLOBALS['sakura_test_transients']['sakura_lottery_innodb_ok'] = '1';
		$GLOBALS['sakura_test_options'][ Settings::OPTION ] = array(
			'lottery_daily_free_times'   => 1,
			'lottery_budget_daily_points' => 50,
			'lottery_cost_type'          => 'points',
			'lottery_wheel_cost'         => 10,
		);
	}

	/**
	 * Free draw: no charge, points prize credited, request settled, commit.
	 *
	 * @return void
	 */
	public function test_free_draw_settles(): void {
		list( $db, $assets, $tx, $service, $ctx ) = $this->make_service();

		$db->rows = array(
			$this->request_row( $ctx ),
			(object) array( 'id' => 5, 'free_used' => '0' ),
			(object) array( 'stock_remaining' => '5' ),
		);
		$db->results = array(
			array( (object) array( 'id' => 1, 'stock_remaining' => '5' ) ),
			array(),
		);
		$db->vars = array( 99, 0, 0 );

		$result = $service->settle( 9, '11111111-1111-4111-8111-111111111111', 7, 'wheel', $this->snapshot() );

		$this->assertSame( 'settled', is_wp_error( $result ) ? $result->get_error_message() : $result['settlement'] );
		$this->assertSame( 1, $tx->calls['commit'] );
		$this->assertSame( 0, $tx->calls['rollback'] );
		$this->assertSame( 110, $assets->wallet['points'] );
		$last = end( $db->updates );
		$this->assertSame( 'settled', $last['data']['request_status'] );
		$this->assertSame( 'awarded', $last['data']['award_status'] );
	}

	/**
	 * A request already settled by another worker replays with full prize data.
	 *
	 * Concurrent duplicates used to return request_id=0 and an empty prize,
	 * which the client reads as "no prize" and then draws again with a new UUID.
	 *
	 * @return void
	 */
	public function test_settled_request_replays_with_full_prize(): void {
		list( $db, $assets, $tx, $service, $ctx ) = $this->make_service();

		$row                  = $this->request_row( $ctx );
		$row->request_status  = 'settled';
		$row->award_status    = 'awarded';
		$row->prize_name      = '积分奖励';
		$row->prize_type      = 'points';
		$row->prize_value     = '10.00';
		$row->prize_payload   = (string) json_encode( array( 'code' => 'CODE-1' ) );
		$row->cost_type       = 'points';
		$row->cost_amount     = '10.00';
		$row->result_json     = (string) json_encode( array( 'rng_context' => $ctx ) );

		$db->rows = array( $row );
		$db->vars = array( 99 );

		$result = $service->settle( 9, '11111111-1111-4111-8111-111111111111', 7, 'wheel', $this->snapshot() );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['replayed'] );
		$this->assertSame( 9, $result['request_id'] );
		$this->assertSame( '积分奖励', $result['prize']->name );
		$this->assertSame( 'CODE-1', $result['award']['payload']['code'] );
		$this->assertSame( 10.0, $result['cost']['amount'] );
		$this->assertSame( 1, $tx->calls['commit'] );
		$this->assertSame( array(), $assets->updates );
	}

	/**
	 * A request older than the snapshot window rejects a now-delisted prize.
	 *
	 * @return void
	 */
	public function test_stale_request_rejects_delisted_prize(): void {
		list( $db, $assets, $tx, $service, $ctx ) = $this->make_service();

		$row             = $this->request_row( $ctx );
		$row->created_at = '2026-12-01 09:00:00';

		$db->rows = array(
			$row,
			(object) array( 'id' => 5, 'free_used' => '0' ),
			(object) array( 'stock_remaining' => '5' ),
		);
		$db->results = array(
			array( (object) array( 'id' => 1, 'stock_remaining' => '5' ) ),
			array(),
		);
		// First scalar is the draw_lock id, second is is_active_item() = 0.
		$db->vars = array( 99, 0 );

		$result = $service->settle( 9, '11111111-1111-4111-8111-111111111111', 7, 'wheel', $this->snapshot() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( '下架', $result->get_error_message() );
		$this->assertSame( 1, $tx->calls['rollback'] );
		$this->assertSame( array(), $assets->updates );
	}

	/**
	 * An unexpected database exception is not shown to the player.
	 *
	 * @return void
	 */
	public function test_unexpected_exception_is_not_exposed(): void {
		list( $db, $assets, $tx, $service, $ctx ) = $this->make_service();

		$db->throwOnInsert = true;
		$db->rows = array(
			$this->request_row( $ctx ),
			(object) array( 'id' => 5, 'free_used' => '0' ),
			(object) array( 'stock_remaining' => '5' ),
		);
		$db->results = array(
			array( (object) array( 'id' => 1, 'stock_remaining' => '5' ) ),
			array(),
		);
		$db->vars = array( 99, 0, 0 );

		$result = $service->settle( 9, '11111111-1111-4111-8111-111111111111', 7, 'wheel', $this->snapshot() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'draw_failed', $result->get_error_code() );
		$this->assertSame( '抽奖结算失败，请稍后再试。', $result->get_error_message() );
		$this->assertStringNotContainsString( 'SQLSTATE', $result->get_error_message() );
		$this->assertSame( 1, $tx->calls['rollback'] );
	}

	/**
	 * A failed charge rolls everything back.
	 *
	 * @return void
	 */
	public function test_charge_failure_rolls_back(): void {
		list( $db, $assets, $tx, $service, $ctx ) = $this->make_service();

		$assets->fail_charge = true;
		$db->rows = array(
			$this->request_row( $ctx ),
			(object) array( 'id' => 5, 'free_used' => '1' ),
			(object) array( 'stock_remaining' => '5' ),
		);
		$db->results = array(
			array( (object) array( 'id' => 1, 'stock_remaining' => '5' ) ),
			array(),
		);
		$db->vars = array( 99 );

		$result = $service->settle( 9, '11111111-1111-4111-8111-111111111111', 7, 'wheel', $this->snapshot() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'draw_failed', $result->get_error_code() );
		$this->assertSame( 1, $tx->calls['rollback'] );
		$last = $db->updates ? end( $db->updates ) : array();
		if ( $last ) {
			$this->assertNotSame( 'settled', $last['data']['request_status'] );
		}
	}

	/**
	 * Zero budget blocks the draw before any charge.
	 *
	 * @return void
	 */
	public function test_budget_block_rolls_back(): void {
		$GLOBALS['sakura_test_options'][ Settings::OPTION ]['lottery_budget_daily_points'] = 0;
		list( $db, $assets, $tx, $service, $ctx ) = $this->make_service();

		$db->rows = array(
			$this->request_row( $ctx ),
			(object) array( 'id' => 5, 'free_used' => '0' ),
			(object) array( 'stock_remaining' => '5' ),
		);
		$db->results = array(
			array( (object) array( 'id' => 1, 'stock_remaining' => '5' ) ),
			array(),
		);
		$db->vars = array( 99 );

		$result = $service->settle( 9, '11111111-1111-4111-8111-111111111111', 7, 'wheel', $this->snapshot() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( '预算', $result->get_error_message() );
		$this->assertSame( array(), $assets->updates );
		$this->assertSame( 1, $tx->calls['rollback'] );
	}

	/**
	 * A physical prize enqueues one idempotent grant.
	 *
	 * @return void
	 */
	public function test_physical_prize_enqueues_grant(): void {
		list( $db, $assets, $tx, $service, $ctx ) = $this->make_service( 'physical' );

		$db->rows = array(
			$this->request_row( $ctx ),
			(object) array( 'id' => 5, 'free_used' => '0' ),
			(object) array( 'stock_remaining' => '5' ),
		);
		$db->results = array(
			array( (object) array( 'id' => 1, 'stock_remaining' => '5' ) ),
			array(),
		);
		$db->vars = array( 99, 0, 0 );

		$result = $service->settle( 9, '11111111-1111-4111-8111-111111111111', 7, 'wheel', $this->snapshot( 'physical' ) );

		$this->assertSame( 'pending_claim', $result['award']['status'] );
		$grant_sql = '';
		foreach ( $db->queries as $query ) {
			if ( false !== strpos( $query['sql'], 'wp_sakura_lottery_grants' ) ) {
				$grant_sql = $query['sql'];
			}
		}
		$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $grant_sql );
		$this->assertSame( array(), $assets->updates );
	}

	/**
	 * Coupons use the theme's password column as the code and keep coupon_ready.
	 *
	 * @return void
	 */
	public function test_coupon_award_uses_theme_password(): void {
		list( $db, $assets, $tx, $service ) = $this->make_service( 'coupon' );

		$db->rows = array(
			null,
			(object) array(
				'id'       => 42,
				'card'     => '',
				'password' => 'COUPON-XYZ',
				'meta'     => serialize( array( 'discount' => array( 'type' => 'cut', 'val' => 5 ), 'title' => '测试优惠码' ) ),
			),
		);
		$db->writeResult = 1;

		$prize = (object) array(
			'prize_type'      => 'coupon',
			'prize_catalog_id' => 9,
			'name'            => '优惠码',
			'card_type'       => 'coupon',
			'inventory_key'   => 'choujiang-youhuima',
		);
		$method = new ReflectionMethod( $service, 'assign_card' );
		$method->setAccessible( true );
		$award = $method->invoke( $service, 7, $prize, '11111111-1111-4111-8111-111111111111', 9, '2026-12-01 10:00:00' );

		$this->assertIsArray( $award );
		$this->assertSame( 'coupon_ready', $award['status'] );
		$this->assertSame( 'COUPON-XYZ', $award['payload']['coupon_code'] );
		$this->assertSame( 'COUPON-XYZ', $award['payload']['code'] );
		$this->assertSame( '测试优惠码', $award['payload']['card_name'] );
		$this->assertSame( array(), $assets->updates );
		$this->assertSame( 0, $tx->calls['commit'] );
	}

	/**
	 * Build a fully wired service.
	 *
	 * @param string $type Prize type for the snapshot item.
	 * @return array{0:SettlementFakeDb,1:SettlementFakeAssets,2:SettlementFakeTransaction,3:Settlement_Service,4:string}
	 */
	private function make_service( string $type = 'points' ): array {
		$db      = new SettlementFakeDb();
		$assets  = new SettlementFakeAssets();
		$tx      = new SettlementFakeTransaction();
		$rng     = new Rng_Service( 'test-salt' );
		$ctx     = 'zse_rng_commit_v1|11111111-1111-4111-8111-111111111111|7|wheel|3|hash|0|';
		$settings = new Settings();

		$service = new Settlement_Service(
			$tx,
			new Requests( $db, $this->schema ),
			new Prizes( $db, $this->schema, $this->clock ),
			new Daily( $db, $this->schema, $this->clock ),
			new Events( $db, $this->schema, $this->clock ),
			new Budget_Service( new Budgets( $db, $this->schema, $this->clock ), $settings ),
			new Grant_Service( new Grants( $db, $this->schema, $this->clock ) ),
			$assets,
			new Prize_Picker( $rng ),
			$rng,
			$settings,
			$this->clock,
			new Audit_Service( new Audit( $db, $this->schema ), $this->clock )
		);

		$this->type = $type;

		return array( $db, $assets, $tx, $service, $ctx );
	}

	/**
	 * Prize type used by the fake snapshot.
	 *
	 * @var string
	 */
	private string $type = 'points';

	/**
	 * Request row with a matching commitment.
	 *
	 * @param string $ctx RNG context.
	 * @return object
	 */
	private function request_row( string $ctx ): object {
		$rng = new Rng_Service( 'test-salt' );

		return (object) array(
			'id'             => 9,
			'user_id'        => 7,
			'game'           => 'wheel',
			'request_status' => 'admitted',
			'award_status'   => 'processing',
			'rng_commit'     => $rng->commitment( $rng->seed( $ctx ), $ctx ),
			'result_json'    => (string) json_encode( array( 'rng_context' => $ctx ) ),
		);
	}

	/**
	 * Snapshot row with one item.
	 *
	 * @param string|null $type Override prize type.
	 * @return object
	 */
	private function snapshot( ?string $type = null ): object {
		$type = $type ?? $this->type;

		return (object) array(
			'id'                => 3,
			'campaign_id'       => 1,
			'snapshot_hash'     => 'hash',
			'algorithm_version' => 'crypto_v1',
			'snapshot_json'     => (string) json_encode(
				array(
					'pools' => array(
						'wheel' => array(
							'id'    => 2,
							'items' => array(
								array(
									'pool_id'            => 2,
									'pool_item_id'       => 11,
									'prize_catalog_id'   => 1,
									'inventory_bucket_id' => 1,
									'stock_remaining'    => 5,
									'weight'             => 1,
									'status'             => 1,
									'catalog_status'     => 1,
									'prize_type'         => $type,
									'name'               => 'prize',
									'prize_value'        => 10,
									'payload'            => array(),
								),
							),
						),
					),
				)
			),
		);
	}
}

/**
 * Pinned clock.
 */
final class LotterySettlementClock implements Clock {

	/**
	 * Now.
	 *
	 * @return string
	 */
	public function now(): string {
		return '2026-12-01 10:00:00';
	}

	/**
	 * Today.
	 *
	 * @return string
	 */
	public function today(): string {
		return '2026-12-01';
	}
}
