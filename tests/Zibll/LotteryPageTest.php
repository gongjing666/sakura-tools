<?php
/**
 * Lottery page-entry tests: template registration, template swap, page lookup.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Frontend\Page;

/**
 * Covers the page template that replaced the old /lucky route.
 */
final class LotteryPageTest extends TestCase {

	/**
	 * Reset the option/post globals and the class cache between tests.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['sakura_test_options']        = array();
		$GLOBALS['sakura_test_page_templates'] = array();
		$GLOBALS['sakura_test_get_posts']      = array();
		$GLOBALS['sakura_test_post_types']     = array();
		$GLOBALS['sakura_test_post_status']    = array();
		$GLOBALS['sakura_test_permalinks']     = array();

		unset(
			$GLOBALS['sakura_test_is_page'],
			$GLOBALS['sakura_test_is_singular'],
			$GLOBALS['sakura_test_queried_id'],
			$GLOBALS['sakura_test_page_by_path']
		);

		Page::flush();
	}

	/**
	 * Drop the cache so the next test starts clean.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		Page::flush();

		parent::tearDown();
	}

	/**
	 * The editor offers the plugin template next to the theme's own templates.
	 *
	 * @return void
	 */
	public function test_page_template_is_offered_to_the_editor(): void {
		// WordPress passes the inspected post as the third filter argument.
		$templates = Page::templates( array( 'pages/forums.php' => 'Forum' ), null, (object) array( 'ID' => 12 ) );

		self::assertArrayHasKey( 'pages/forums.php', $templates );
		self::assertArrayHasKey( Page::TEMPLATE, $templates );
		self::assertSame( '抽奖中心（沉浸式）', $templates[ Page::TEMPLATE ] );
	}

	/**
	 * Selecting the template swaps the theme's page.php for the plugin view.
	 *
	 * @return void
	 */
	public function test_template_include_swaps_the_theme_template(): void {
		$GLOBALS['sakura_test_is_page']           = true;
		$GLOBALS['sakura_test_queried_id']        = 12;
		$GLOBALS['sakura_test_page_templates'][12] = Page::TEMPLATE;

		self::assertSame(
			SAKURA_TOOLS_PATH . 'includes/views/lottery-page.php',
			Page::template_include( '/theme/page.php' )
		);
	}

	/**
	 * The retired Site Enhance template slug is still honoured.
	 *
	 * @return void
	 */
	public function test_retired_template_slug_is_honoured(): void {
		$GLOBALS['sakura_test_is_page']           = true;
		$GLOBALS['sakura_test_queried_id']        = 12;
		$GLOBALS['sakura_test_page_templates'][12] = Page::LEGACY_TEMPLATE;

		self::assertSame(
			SAKURA_TOOLS_PATH . 'includes/views/lottery-page.php',
			Page::template_include( '/theme/page.php' )
		);
	}

	/**
	 * Every other page keeps the theme template.
	 *
	 * @return void
	 */
	public function test_template_include_keeps_other_pages(): void {
		$GLOBALS['sakura_test_is_page']           = true;
		$GLOBALS['sakura_test_queried_id']        = 12;
		$GLOBALS['sakura_test_page_templates'][12] = 'pages/forums.php';

		self::assertSame( '/theme/page.php', Page::template_include( '/theme/page.php' ) );
	}

	/**
	 * The entry is detected only through the page template.
	 *
	 * @return void
	 */
	public function test_is_entry_follows_the_page_template(): void {
		self::assertFalse( Page::is_entry() );

		$GLOBALS['sakura_test_queried_id']        = 12;
		$GLOBALS['sakura_test_page_templates'][12] = Page::TEMPLATE;

		self::assertTrue( Page::is_entry() );

		$GLOBALS['sakura_test_page_templates'][12] = 'pages/forums.php';

		self::assertFalse( Page::is_entry() );
	}

	/**
	 * A page already carrying the template is adopted by the admin-only path.
	 *
	 * @return void
	 */
	public function test_maybe_adopt_takes_over_a_template_page(): void {
		$GLOBALS['sakura_test_get_posts']        = array( 99 );
		$GLOBALS['sakura_test_post_status'][99]  = 'publish';
		$GLOBALS['sakura_test_post_types'][99]   = 'page';
		$GLOBALS['sakura_test_can']              = true;

		Page::maybe_adopt();

		self::assertSame( 99, Page::page_id() );
		self::assertSame( 99, (int) $GLOBALS['sakura_test_options'][ Page::OPTION ] );
	}

	/**
	 * Front-end requests never scan: the id comes from the saved option.
	 *
	 * @return void
	 */
	public function test_page_id_does_not_scan_on_its_own(): void {
		$GLOBALS['sakura_test_get_posts']        = array( 99 );
		$GLOBALS['sakura_test_post_status'][99]  = 'publish';
		$GLOBALS['sakura_test_post_types'][99]   = 'page';

		self::assertSame( 0, Page::page_id() );
	}

	/**
	 * The saved page id resolves to its permalink for plugin links.
	 *
	 * @return void
	 */
	public function test_entry_url_uses_the_saved_page(): void {
		$GLOBALS['sakura_test_options'][ Page::OPTION ] = 99;
		$GLOBALS['sakura_test_post_status'][99]         = 'publish';
		$GLOBALS['sakura_test_post_types'][99]          = 'page';
		$GLOBALS['sakura_test_permalinks'][99]          = 'https://example.test/lucky';

		self::assertSame( 'https://example.test/lucky', Page::entry_url() );
	}

	/**
	 * The removed /lucky rewrite marker is consumed once.
	 *
	 * @return void
	 */
	public function test_legacy_route_marker_is_dropped(): void {
		$GLOBALS['sakura_test_options']['sakura_lottery_rewrite_version'] = 'page';

		Page::maybe_drop_legacy_route();

		self::assertArrayNotHasKey( 'sakura_lottery_rewrite_version', $GLOBALS['sakura_test_options'] );
	}
}
