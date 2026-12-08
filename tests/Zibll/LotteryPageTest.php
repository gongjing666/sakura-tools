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
 * Covers the page template that replaced the bare /lucky route.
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
		// WordPress passes the inspected post object as the third filter argument.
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
		$GLOBALS['sakura_test_is_page']     = true;
		$GLOBALS['sakura_test_queried_id']  = 12;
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
		$GLOBALS['sakura_test_is_page']     = true;
		$GLOBALS['sakura_test_queried_id']  = 12;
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
		$GLOBALS['sakura_test_is_page']     = true;
		$GLOBALS['sakura_test_queried_id']  = 12;
		$GLOBALS['sakura_test_page_templates'][12] = 'pages/forums.php';

		self::assertSame( '/theme/page.php', Page::template_include( '/theme/page.php' ) );
	}

	/**
	 * A page already carrying the template is adopted by the admin-only path.
	 *
	 * @return void
	 */
	public function test_maybe_adopt_takes_over_a_template_page(): void {
		$GLOBALS['sakura_test_get_posts']       = array( 99 );
		$GLOBALS['sakura_test_post_status'][99] = 'publish';
		$GLOBALS['sakura_test_post_types'][99]  = 'page';
		$GLOBALS['sakura_test_can']             = true;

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
		$GLOBALS['sakura_test_get_posts']       = array( 99 );
		$GLOBALS['sakura_test_post_status'][99] = 'publish';
		$GLOBALS['sakura_test_post_types'][99]  = 'page';

		self::assertSame( 0, Page::page_id() );
	}

	/**
	 * Without a page the entry stays on the /lucky route.
	 *
	 * @return void
	 */
	public function test_no_page_means_no_entry_url(): void {
		self::assertSame( 0, Page::page_id() );
		self::assertSame( '', Page::entry_url() );
		self::assertFalse( Page::owns_route() );
	}

	/**
	 * A page stored in the historical /lucky slot takes over the route.
	 *
	 * @return void
	 */
	public function test_owns_route_only_for_the_historical_slug(): void {
		$GLOBALS['sakura_test_options'][ Page::OPTION ] = 99;
		$GLOBALS['sakura_test_post_status'][99]         = 'publish';
		$GLOBALS['sakura_test_post_types'][99]          = 'page';
		$GLOBALS['sakura_test_permalinks'][99]          = 'https://example.test/lucky/';

		self::assertSame( '/lucky/', Page::route_path() );
		self::assertTrue( Page::owns_route() );

		$GLOBALS['sakura_test_permalinks'][99] = 'https://example.test/choujiang/';

		self::assertFalse( Page::owns_route() );
	}
}
