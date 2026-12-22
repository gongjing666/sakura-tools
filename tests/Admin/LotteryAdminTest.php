<?php
/**
 * The lottery admin information architecture and its settings-card mapping.
 *
 * Two things broke while the six tabs were being built and are locked here:
 * a renamed tab must keep its position, and a renamed card id must still map
 * to the settings key the REST controller knows (campaign/risk/animation/copy).
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Admin\Layout;
use Sakura\ImageOptimizer\Admin\Registry;
use Sakura\ImageOptimizer\Zibll\Lottery\Admin\Economics_Payload;
use Sakura\ImageOptimizer\Zibll\Lottery\Admin\Environment_Payload;
use Sakura\ImageOptimizer\Zibll\Lottery\Admin\Environment_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Admin\Pools_Payload;
use Sakura\ImageOptimizer\Zibll\Lottery\Admin\Rules_Payload;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;

final class LotteryAdminTest extends TestCase {

	/**
	 * Previous database double.
	 *
	 * @var mixed
	 */
	private $previous_wpdb;

	/**
	 * Install an empty option store and remove the database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['sakura_test_options'] = array();
		$GLOBALS['sakura_test_can']     = true;
		$_GET                           = array();
		$this->previous_wpdb            = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']                = null;
	}

	/**
	 * Restore globals.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$GLOBALS['wpdb']                = $this->previous_wpdb;
		$GLOBALS['sakura_test_options'] = array();
		$GLOBALS['sakura_test_can']     = true;
		$_GET                           = array();

		parent::tearDown();
	}

	/**
	 * Eight tabs, in reading order, with 环境自检 first.
	 *
	 * @return void
	 */
	public function test_lottery_tabs_keep_their_order(): void {
		self::assertSame(
			array( 'environment', 'rules', 'pools', 'board', 'fulfillment', 'records', 'audit', 'economics' ),
			Registry::tabs( 'lottery' )
		);
	}

	/**
	 * Every editable rules card carries the REST settings key, not its DOM id.
	 *
	 * @return void
	 */
	public function test_rules_cards_map_to_a_settings_card(): void {
		$payload = ( new Rules_Payload() )->build();
		$cards   = array_column( (array) $payload['cards'], null, 'id' );

		self::assertSame(
			array( 'rules-status', 'rules-copy', 'rules-campaign', 'rules-risk', 'rules-budget', 'rules-animation' ),
			array_keys( $cards )
		);
		self::assertSame(
			Layout::PAGES['lottery-rules']['order'],
			array_keys( $cards )
		);

		foreach ( $cards as $id => $card ) {
			if ( empty( $card['fields'] ) ) {
				continue;
			}

			self::assertArrayHasKey( 'save_card', $card, $id . ': editable card needs save_card' );
			self::assertArrayHasKey( $card['save_card'], Settings::CARDS, $id . ': unknown settings card' );
		}
	}

	/**
	 * Every card carries the placement the grid reads.
	 *
	 * Card() turns placement into the --g-card-* custom properties; a card
	 * without it falls back to the span-6 default and Layout::PAGES is never
	 * consulted — the page then auto-flows two-up rows the table never asked
	 * for (fixed 2026-12-01). The arrangement itself is pinned here too: status
	 * and copy share the first row, the three settings cards own theirs.
	 *
	 * @return void
	 */
	public function test_rules_cards_carry_their_layout_placement(): void {
		$payload = ( new Rules_Payload() )->build();
		$by_row  = array();

		foreach ( $payload['cards'] as $card ) {
			$id = (string) $card['id'];

			self::assertArrayHasKey( 'placement', $card, $id . ': card needs a placement' );
			self::assertSame( Layout::card( 'lottery-rules', $id ), $card['placement'], $id . ': placement must come from Layout::PAGES' );
			self::assertSame( 12 === (int) $card['placement'][2], (bool) ( $card['wide'] ?? false ), $id . ': wide follows the span' );

			$by_row[ (int) $card['placement'][0] ][] = $id;
		}

		self::assertSame( array( 'rules-status', 'rules-copy' ), $by_row[1] ?? array(), 'status and copy share the first row' );

		$indexed = array_column( $payload['cards'], null, 'id' );

		foreach ( array( 'rules-campaign', 'rules-risk', 'rules-budget', 'rules-animation' ) as $id ) {
			self::assertSame( 12, (int) $indexed[ $id ]['placement'][2], $id . ': settings cards are full width' );
			self::assertSame( array( $id ), $by_row[ (int) $indexed[ $id ]['placement'][0] ], $id . ': settings card owns its row' );
		}
	}

	/**
	 * The activity window is one field opened in one dialog.
	 *
	 * The two retired datetime fields (开始时间 / 结束时间) collapsed into a
	 * single datetime_range field whose value carries both sides, so a card
	 * save can no longer write half a window.
	 *
	 * @return void
	 */
	public function test_rules_window_is_one_field_with_one_dialog(): void {
		$payload = ( new Rules_Payload() )->build();
		$cards   = array_column( $payload['cards'], null, 'id' );
		$fields  = array_column( $cards['rules-campaign']['fields'], null, 'key' );

		self::assertArrayNotHasKey( 'lottery_start_at', $fields );
		self::assertArrayNotHasKey( 'lottery_end_at', $fields );
		self::assertArrayHasKey( 'lottery_window', $fields );
		self::assertSame( 'datetime_range', $fields['lottery_window']['type'] );
		self::assertSame( '开始时间~结束时间', $fields['lottery_window']['label'] );

		self::assertArrayHasKey( 'lottery_window', $cards['rules-campaign']['values'] );
		self::assertArrayNotHasKey( 'lottery_start_at', $cards['rules-campaign']['values'] );
	}

	/**
	 * Every field the island renders carries the keys FieldControl reads.
	 *
	 * The renderer prints a title band (.field__main) and a control band
	 * (.field__control) for every field, switches included; a descriptor without
	 * id / name / label prints an empty band and the two-column grid stops
	 * lining up. The save label is fixed too: four cards, one wording.
	 *
	 * @return void
	 */
	public function test_rules_field_descriptors_are_complete(): void {
		$payload = ( new Rules_Payload() )->build();

		self::assertSame( '保存设置', $payload['strings']['save'] );

		foreach ( $payload['cards'] as $card ) {
			if ( empty( $card['fields'] ) ) {
				continue;
			}

			foreach ( $card['fields'] as $field ) {
				$key = (string) ( $field['key'] ?? '' );

				self::assertNotSame( '', $key, $card['id'] . ': field needs a key' );
				self::assertArrayHasKey( 'id', $field, $key . ': field needs an id' );
				self::assertArrayHasKey( 'name', $field, $key . ': field needs a name' );
				self::assertNotSame( '', (string) ( $field['label'] ?? '' ), $key . ': field needs a label' );
				self::assertContains(
					(string) ( $field['type'] ?? '' ),
					array( 'toggle', 'number', 'text', 'select', 'textarea', 'datetime', 'datetime_range' ),
					$key . ': unknown field type'
				);
			}
		}
	}

	/**
	 * The repair endpoint only accepts the documented steps plus "all".
	 *
	 * @return void
	 */
	public function test_environment_repair_steps_are_closed(): void {
		self::assertSame( array( 'all', 'tables', 'option', 'cron', 'page' ), Environment_Service::STEPS );
	}

	/**
	 * Environment checks read the aliased metadata keys on MySQL 8/9.
	 *
	 * MySQL labels information_schema columns as TABLE_NAME / ENGINE while
	 * MariaDB labels them lowercase; reading ->table_name silently returned no
	 * rows on MySQL and reported all 16 tables missing. The query aliases both
	 * columns so the result keys no longer depend on the server.
	 *
	 * @return void
	 */
	public function test_environment_checks_read_aliased_table_metadata(): void {
		$wpdb         = new \wpdb();
		$wpdb->prefix = 'wp_';
		$tables       = ( new Schema( 'wp_' ) )->tables();

		foreach ( $tables as $name ) {
			$wpdb->rows[] = (object) array(
				'name'           => $name,
				'storage_engine' => 'InnoDB',
			);
		}

		$service = new Environment_Service( $wpdb );
		$checks  = array_column( $service->checks(), null, 'key' );

		self::assertSame( '16 / 16', $checks['tables']['value'] );
		self::assertSame( 'ok', $checks['tables']['tone'] );
		self::assertStringContainsString( 'AS name', $wpdb->queries[0] );
		self::assertStringContainsString( 'AS storage_engine', $wpdb->queries[0] );

		// One read covers the 16-table group and one covers the card table;
		// every per-table lookup inside checks() must reuse the memo instead of
		// repeating the information_schema query (Query Monitor flagged five).
		self::assertSame( 2, $wpdb->result_reads );

		$service->checks();

		self::assertSame( 2, $wpdb->result_reads, 're-checking on the same service must reuse the metadata memo' );
	}

	/**
	 * The environment cards take the 7/5 layout the table declares.
	 *
	 * Without placement the shared Card falls back to span 6, so the checks
	 * list, versions and repair cards auto-flow into a 6/6/6 grid instead of
	 * the left 7 spanning two rows and the right 5 stacking. Fixed 2026-12-06.
	 *
	 * @return void
	 */
	public function test_environment_cards_carry_their_layout_placement(): void {
		$payload = ( new Environment_Payload() )->build();
		$cards   = array_column( $payload['cards'], null, 'id' );

		self::assertSame( array( 'env-checks', 'env-versions', 'env-repair' ), array_keys( $cards ) );
		self::assertSame( Layout::PAGES['lottery-environment']['order'], array_keys( $cards ) );
		self::assertSame( array( 1, 1, 7 ), $cards['env-checks']['placement'] );
		self::assertSame( array( 1, 8, 5 ), $cards['env-versions']['placement'] );
		self::assertSame( array( 2, 8, 5 ), $cards['env-repair']['placement'] );

		foreach ( $cards as $id => $card ) {
			self::assertSame( Layout::card( 'lottery-environment', $id ), $card['placement'], $id . ': placement must come from Layout::PAGES' );
		}
	}

	/**
	 * Both economics cards are full-width rows, not the span-6 default.
	 *
	 * They used to auto-flow side by side because the payload never forwarded
	 * Layout::card(); the table has asked for 12 + 12 since the six-tab
	 * redesign. Fixed 2026-12-06.
	 *
	 * @return void
	 */
	public function test_economics_cards_carry_their_layout_placement(): void {
		$payload = ( new Economics_Payload() )->build();
		$cards   = array_column( $payload['cards'], null, 'id' );

		self::assertSame( array( 'econ-games', 'econ-dice' ), array_keys( $cards ) );
		self::assertSame( Layout::PAGES['lottery-economics']['order'], array_keys( $cards ) );
		self::assertSame( array( 1, 1, 12 ), $cards['econ-games']['placement'] );
		self::assertSame( array( 2, 1, 12 ), $cards['econ-dice']['placement'] );
		self::assertTrue( $cards['econ-games']['wide'] );
		self::assertTrue( $cards['econ-dice']['wide'] );

		foreach ( $cards as $id => $card ) {
			self::assertSame( Layout::card( 'lottery-economics', $id ), $card['placement'], $id . ': placement must come from Layout::PAGES' );
		}
	}

	/**
	 * The pools page ships one shared card, not one card per game.
	 *
	 * @return void
	 */
	public function test_pools_page_ships_one_shared_card(): void {
		$payload = ( new Pools_Payload() )->build();

		self::assertSame( array( 'pool-shared' ), $payload['page']['skeleton']['cards'] );
		self::assertCount( 1, $payload['cards'] );
		self::assertSame( 'pool-shared', $payload['cards'][0]['id'] );
		self::assertSame( 'shared', $payload['cards'][0]['pool']['game'] );
		self::assertSame( array( 1, 1, 12 ), $payload['cards'][0]['placement'] );
		self::assertTrue( $payload['cards'][0]['wide'] );
		self::assertArrayHasKey( 'audience', $payload['strings'] );
		self::assertArrayHasKey( 'audienceWheel', $payload['strings'] );
		self::assertArrayHasKey( 'stocks', $payload['cards'][0]['pool'] );
		self::assertIsArray( $payload['cards'][0]['pool']['stocks'] );
		self::assertArrayHasKey( 'bindings', $payload['cards'][0]['pool'] );
		self::assertIsArray( $payload['cards'][0]['pool']['bindings'] );
		self::assertArrayHasKey( 'cardStock', $payload['strings'] );
		self::assertArrayHasKey( 'cardStockOption', $payload['strings'] );
	}

	/**
	 * The pools page hands the island one absolute URL for the batch toggle.
	 *
	 * 14 §3: the island never concatenates a path; the batch endpoint and every
	 * string the bulk toolbar reads must arrive in the payload.
	 *
	 * @return void
	 */
	public function test_pools_payload_exposes_batch_toggle(): void {
		$payload = ( new Pools_Payload() )->build();

		self::assertArrayHasKey( 'toggleBatch', $payload['rest']['pools'] );
		self::assertSame(
			esc_url_raw( rest_url( 'sakura-tools/v1/zibll/lottery/pools/shared/toggle-batch' ) ),
			$payload['rest']['pools']['toggleBatch']
		);

		foreach ( array( 'selectAll', 'selectColumn', 'selectRow', 'selectedCount', 'bulkToolbar', 'bulkEnable', 'bulkDisable', 'bulkDelete', 'bulkClear', 'bulkDeleteTitle', 'bulkDeleteMessage', 'bulkDeleteConfirm', 'bulkToggleFailed', 'bulkNeedsClean', 'bulkBusy', 'cancel' ) as $key ) {
			self::assertArrayHasKey( $key, $payload['strings'], $key );
			self::assertNotSame( '', $payload['strings'][ $key ], $key );
		}
	}
}
