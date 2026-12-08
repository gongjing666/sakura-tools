<?php
/**
 * Shipping a physical prize: the claim_submitted → shipped transition and the
 * parcel record it has to leave behind.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Audit;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Events;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Claims_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Records_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Rng_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Transaction;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;

/**
 * Records every write so the assertions can look at what was stored.
 */
final class ShippingFakeDb implements Db {

	/**
	 * Prepared statements.
	 *
	 * @var array<int,string>
	 */
	public array $prepared = array();

	/**
	 * Arguments of the latest prepared statement.
	 *
	 * @var array<int,mixed>
	 */
	public array $prepared_args = array();

	/**
	 * Update calls: table + data.
	 *
	 * @var array<int,array{table:string,data:array<string,mixed>}>
	 */
	public array $updated = array();

	/**
	 * Row handed to every get_row() call.
	 *
	 * @var object|null
	 */
	public ?object $row = null;

	/**
	 * Prepare.
	 *
	 * @param string $query SQL.
	 * @param mixed  ...$args Args.
	 * @return string
	 */
	public function prepare( string $query, ...$args ): string {
		$this->prepared[]    = $query;
		$this->prepared_args = $args;

		return $query;
	}

	/**
	 * Canned row.
	 *
	 * @param string $query SQL.
	 * @return object|null
	 */
	public function get_row( string $query ): ?object {
		// The claim lookup in detail() runs against the same canned row slot; give
		// it nothing so the assertions only see the request row.
		if ( false !== stripos( $query, 'claims' ) ) {
			return null;
		}

		return $this->row;
	}

	/**
	 * Scalar; a SHOW TABLES probe always finds the table.
	 *
	 * @param string $query SQL.
	 * @return mixed
	 */
	public function get_var( string $query ) {
		$probe = false !== stripos( $query, 'SHOW TABLES' ) || false !== stripos( $query, 'information_schema' );

		return $probe ? 'wp_sakura_lottery_requests' : 0;
	}

	/**
	 * No rows.
	 *
	 * @param string $query SQL.
	 * @return array<int,object>
	 */
	public function get_results( string $query ): array {
		return array();
	}

	/**
	 * One affected row. Claim upserts arrive as prepared statements, so the
	 * third bound value (the tracking JSON) is what the assertions read.
	 *
	 * @param string $query SQL.
	 * @return int
	 */
	public function query( string $query ) {
		if ( false !== stripos( $query, 'claims' ) ) {
			$this->updated[] = array(
				'table' => 'claims',
				'data'  => array( 'tracking_data' => (string) ( $this->prepared_args[2] ?? '' ) ),
			);
		}

		return 1;
	}

	/**
	 * One inserted row.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $data Data.
	 * @param array<int,string>   $format Formats.
	 * @return int
	 */
	public function insert( string $table, array $data, array $format = array() ) {
		return 1;
	}

	/**
	 * Record the update.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $data Data.
	 * @param array<string,mixed> $where Where.
	 * @param array<int,string>   $format Formats.
	 * @param array<int,string>   $where_format Where formats.
	 * @return int
	 */
	public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() ) {
		$this->updated[] = array( 'table' => $table, 'data' => $data );

		return 1;
	}

	/**
	 * Data written to a table, latest first.
	 *
	 * @param string $needle Table suffix.
	 * @return array<string,mixed>|null
	 */
	public function last_update( string $needle ): ?array {
		foreach ( array_reverse( $this->updated ) as $call ) {
			if ( false !== strpos( $call['table'], $needle ) ) {
				return $call['data'];
			}
		}

		return null;
	}
}

/**
 * Always-commit transaction.
 */
final class ShippingFakeTx implements Transaction {

	/**
	 * Begin.
	 *
	 * @return bool
	 */
	public function begin(): bool {
		return true;
	}

	/**
	 * Commit.
	 *
	 * @return bool
	 */
	public function commit(): bool {
		return true;
	}

	/**
	 * Rollback.
	 *
	 * @return bool
	 */
	public function rollback(): bool {
		return true;
	}
}

/**
 * Fixed clock.
 */
final class ShippingFakeClock implements Clock {

	/**
	 * Now.
	 *
	 * @return string
	 */
	public function now(): string {
		return '2026-12-07 12:00:00';
	}

	/**
	 * Today.
	 *
	 * @return string
	 */
	public function today(): string {
		return '2026-12-07';
	}
}

/**
 * Shipping transition tests.
 */
final class LotteryShippingTest extends TestCase {

	/**
	 * Schema bound to the test prefix.
	 *
	 * @var Schema
	 */
	private Schema $schema;

	/**
	 * Database double.
	 *
	 * @var ShippingFakeDb
	 */
	private ShippingFakeDb $db;

	/**
	 * Service under test.
	 *
	 * @var Records_Service
	 */
	private Records_Service $service;

	/**
	 * Build a records service with a claim service attached.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$GLOBALS['sakura_test_options'] = array();
		$this->schema                   = new Schema( 'wp_' );
		$this->db                       = new ShippingFakeDb();
		$clock                          = new ShippingFakeClock();

		$claims = new Claims_Service(
			$this->db,
			$this->schema,
			$clock,
			new ShippingFakeTx(),
			new \Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Requests( $this->db, $this->schema, $clock ),
			new Events( $this->db, $this->schema, $clock ),
			new Audit_Service( new Audit( $this->db, $this->schema ), $clock )
		);

		$this->service = new Records_Service(
			$this->db,
			$this->schema,
			$clock,
			new Events( $this->db, $this->schema, $clock ),
			new Audit_Service( new Audit( $this->db, $this->schema ), $clock ),
			new Rng_Service( 'test-salt' ),
			$claims,
			new ShippingFakeTx()
		);
	}

	/**
	 * A submitted claim turns into a shipped record with a parcel record.
	 *
	 * @return void
	 */
	public function test_claim_submitted_can_be_shipped_with_tracking(): void {
		$this->db->row = $this->request_row( 'claim_submitted' );

		$result = $this->service->update(
			7,
			array(
				'status'   => 'shipped',
				'tracking' => array(
					'company_code' => 'shunfeng',
					'company_name' => '顺丰速运',
					'number'       => 'SF 1234 5678',
					'note'         => '已随包裹寄出',
				),
			),
			1
		);

		$this->assertIsArray( $result, 'shipping must succeed' );

		$request_update = $this->db->last_update( 'requests' );
		$this->assertSame( 'shipped', $request_update['award_status'] ?? null );
		$this->assertSame( 'shipped', $request_update['fulfillment_status'] ?? null );

		$claim_update = $this->db->last_update( 'claims' );
		$this->assertNotNull( $claim_update, 'the parcel record must be stored on the claim' );

		$tracking = json_decode( (string) ( $claim_update['tracking_data'] ?? '' ), true );
		$this->assertIsArray( $tracking );
		$this->assertSame( '顺丰速运', $tracking['company_name'] ?? '' );
		$this->assertSame( 'SF12345678', $tracking['number'] ?? '', 'spaces are stripped from the number' );
		$this->assertSame( 'shunfeng', $tracking['company_code'] ?? '' );
		$this->assertSame( '已随包裹寄出', $tracking['note'] ?? '' );
		$this->assertSame( '2026-12-07 12:00:00', $tracking['shipped_at'] ?? '' );
	}

	/**
	 * Shipping without a carrier or number is refused before anything is written.
	 *
	 * @return void
	 */
	public function test_shipped_requires_company_and_number(): void {
		$this->db->row = $this->request_row( 'claim_submitted' );

		$result = $this->service->update(
			7,
			array(
				'status'   => 'shipped',
				'tracking' => array( 'company_name' => '顺丰速运', 'number' => '' ),
			),
			1
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'tracking_required', $result->get_error_code() );
		$this->assertSame( array(), $this->db->updated, 'nothing may be written when the parcel data is incomplete' );
	}

	/**
	 * A shipped parcel cannot be marked delivered twice through shipping again,
	 * and it can still be completed.
	 *
	 * @return void
	 */
	public function test_shipped_can_only_move_to_fulfilled_or_cancelled(): void {
		$this->assertSame( array( 'fulfilled', 'cancelled' ), Records_Service::TRANSITIONS['shipped'] );
		$this->assertContains( 'shipped', Records_Service::MANUAL_TARGETS );
		$this->assertContains( 'shipped', Records_Service::STATUSES );
		$this->assertContains( 'shipped', Records_Service::TRANSITIONS['claim_submitted'] );

		$this->db->row = $this->request_row( 'shipped' );
		$result        = $this->service->update( 7, array( 'status' => 'shipped' ), 1 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'record_transition_invalid', $result->get_error_code() );
	}

	/**
	 * One request row.
	 *
	 * @param string $status Award status.
	 * @return object
	 */
	private function request_row( string $status ): object {
		return (object) array(
			'id'             => 7,
			'user_id'        => 3,
			'game'           => 'wheel',
			'prize_name'     => '实物-樱花马克杯',
			'prize_type'     => 'physical',
			'prize_value'    => 0,
			'award_status'   => $status,
			'request_status' => 'settled',
			'request_uuid'   => '11111111-1111-4111-8111-111111111111',
			'result_json'    => '{}',
			'created_at'     => '2026-12-07 10:00:00',
		);
	}
}
