<?php
/**
 * Lottery uninstall: tables, options and transients.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Frontend\Page;
use Sakura\ImageOptimizer\Zibll\Lottery\Lifecycle;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Board_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;

require_once dirname( __DIR__, 2 ) . '/src/Zibll/Lottery/Schema.php';
require_once dirname( __DIR__, 2 ) . '/src/Zibll/Lottery/Settings.php';
require_once dirname( __DIR__, 2 ) . '/src/Zibll/Lottery/Frontend/Page.php';
require_once dirname( __DIR__, 2 ) . '/src/Zibll/Lottery/Services/Board_Service.php';
require_once dirname( __DIR__, 2 ) . '/src/Zibll/Lottery/Lifecycle.php';

/**
 * A lottery uninstall must never leave an orphan table or a stale marker.
 */
final class LotteryUninstallTest extends TestCase {

	/**
	 * Every test starts from a clean option/transient/post shim.
	 */
	protected function setUp(): void {
		$GLOBALS['sakura_test_options']    = array();
		$GLOBALS['sakura_test_transients'] = array();
		$GLOBALS['sakura_test_post_meta']  = array();
		$GLOBALS['sakura_test_post_status'] = array();
		$GLOBALS['sakura_test_post_types']  = array();
	}

	/**
	 * Opt-in deletion drops all 16 tables, the settings, the pointer and the
	 * template reference, but keeps the page itself (it is content).
	 */
	public function test_delete_data_drops_every_lottery_table_and_keeps_the_page(): void {
		$db = $this->fake_db();

		$GLOBALS['sakura_test_options'] = array(
			Settings::OPTION                 => array( 'lottery_enabled' => 1 ),
			Schema::VERSION_OPTION           => Schema::VERSION,
			Page::OPTION                     => 42,
			Schema::ERROR_OPTION             => 1700000000,
			Page::LEGACY_ROUTE_OPTION        => '1',
			'sakura_other_plugin_option'     => 'keep me',
		);
		$GLOBALS['sakura_test_post_status'][42] = 'publish';
		$GLOBALS['sakura_test_post_types'][42]  = 'page';
		$GLOBALS['sakura_test_post_meta'][42]['_wp_page_template'] = Page::TEMPLATE;
		$GLOBALS['sakura_test_transients'] = array(
			Schema::READY_TRANSIENT          => '1',
			Page::MISS_TRANSIENT             => '1',
			'sakura_lottery_innodb_ok'       => '1',
			'sakura_lottery_economics_report' => array(),
		);

		try {
			Lifecycle::uninstall( true );
		} finally {
			$db->restore();
		}

		$schema = new Schema( 't_' );
		self::assertCount( 16, $schema->tables() );
		foreach ( $schema->tables() as $name ) {
			self::assertContains( "DROP TABLE IF EXISTS `{$name}`", $db->queries, $name . ' must be dropped' );
		}

		self::assertArrayNotHasKey( Settings::OPTION, $GLOBALS['sakura_test_options'] );
		self::assertArrayNotHasKey( Schema::VERSION_OPTION, $GLOBALS['sakura_test_options'] );
		self::assertArrayNotHasKey( Page::OPTION, $GLOBALS['sakura_test_options'] );
		self::assertArrayNotHasKey( Schema::ERROR_OPTION, $GLOBALS['sakura_test_options'] );
		self::assertArrayNotHasKey( Page::LEGACY_ROUTE_OPTION, $GLOBALS['sakura_test_options'] );
		self::assertArrayHasKey( 'sakura_other_plugin_option', $GLOBALS['sakura_test_options'], 'foreign options must survive' );

		self::assertArrayNotHasKey( '_wp_page_template', $GLOBALS['sakura_test_post_meta'][42] );
		self::assertSame( array(), $GLOBALS['sakura_test_transients'] );
	}

	/**
	 * Keeping data still removes markers, shard pins and transient flags: they
	 * describe the plugin, not the site owner's data.
	 */
	public function test_keep_data_still_removes_derived_state(): void {
		$db = $this->fake_db();

		$GLOBALS['sakura_test_options'] = array(
			Settings::OPTION          => array( 'lottery_enabled' => 1 ),
			Schema::VERSION_OPTION    => Schema::VERSION,
			Page::OPTION              => 42,
			Schema::ERROR_OPTION      => 1700000000,
			Page::LEGACY_ROUTE_OPTION => '1',
		);
		$GLOBALS['sakura_test_post_status'][42] = 'publish';
		$GLOBALS['sakura_test_post_types'][42]  = 'page';
		$GLOBALS['sakura_test_transients'] = array(
			Schema::READY_TRANSIENT           => '1',
			Page::MISS_TRANSIENT              => '1',
			'sakura_lottery_innodb_ok'        => '1',
			'sakura_lottery_economics_report' => array(),
		);

		try {
			Lifecycle::uninstall( false );
		} finally {
			$db->restore();
		}

		foreach ( $db->queries as $query ) {
			self::assertStringNotContainsString( 'DROP TABLE', $query );
		}

		self::assertArrayHasKey( Settings::OPTION, $GLOBALS['sakura_test_options'] );
		self::assertArrayHasKey( Schema::VERSION_OPTION, $GLOBALS['sakura_test_options'] );
		self::assertArrayHasKey( Page::OPTION, $GLOBALS['sakura_test_options'] );
		self::assertArrayNotHasKey( Schema::ERROR_OPTION, $GLOBALS['sakura_test_options'] );
		self::assertArrayNotHasKey( Page::LEGACY_ROUTE_OPTION, $GLOBALS['sakura_test_options'] );
		self::assertSame( array(), $GLOBALS['sakura_test_transients'] );

		self::assertNotEmpty( $db->queries, 'the budget shard pins must be swept' );
		self::assertStringContainsString( 'DELETE FROM t_options', $db->queries[0] );
		self::assertNotEmpty( $db->likes() );
		self::assertStringContainsString( 'sakura_lottery_budget_shards_', $db->likes()[0] );
	}

	/**
	 * Remove the cron worker even when the data is kept.
	 */
	public function test_uninstall_clears_the_grant_worker(): void {
		$db = $this->fake_db();
		$GLOBALS['sakura_test_unscheduled'] = array();

		try {
			Lifecycle::uninstall( false );
		} finally {
			$db->restore();
		}

		self::assertContains( Lifecycle::CRON_HOOK, $GLOBALS['sakura_test_unscheduled'] );
	}

	/**
	 * Install a recording wpdb double for the duration of one test.
	 *
	 * @return Sakura_Test_Wpdb
	 */
	private function fake_db(): Sakura_Test_Wpdb {
		$double = new Sakura_Test_Wpdb();
		$double->install();

		return $double;
	}
}
