<?php
/**
 * Media cabinet activity sort helpers.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Nboke\UserFiles\Repositories\Folders;

/**
 * A request may only pick a key; the ORDER BY fragment stays server-owned.
 */
final class UserFilesFolderSortTest extends TestCase {

	/**
	 * Unknown or empty keys fall back to the shipped default.
	 */
	public function test_sort_keys_are_whitelisted(): void {
		$default = Folders::order_by( 'recent_desc' );

		$this->assertSame( $default, Folders::order_by( 'bogus' ) );
		$this->assertSame( $default, Folders::order_by( '' ) );
		$this->assertSame( 'roots.id ASC', Folders::order_by( 'id' ) );
		$this->assertStringContainsString( 'pending_requests DESC', Folders::order_by( 'pending_desc' ) );
		$this->assertStringContainsString( 'pending_requests ASC', Folders::order_by( 'pending_asc' ) );
	}

	/**
	 * The upload counter follows the selected window, and "all" orders by the
	 * lifetime total instead of pretending there is a window.
	 */
	public function test_upload_counter_follows_the_window(): void {
		$this->assertStringContainsString( 'us.recent_7d DESC', Folders::order_by( 'recent_desc', '7d' ) );
		$this->assertStringContainsString( 'us.recent_30d ASC', Folders::order_by( 'recent_asc' ) );
		$this->assertStringContainsString( 'us.recent_365d DESC', Folders::order_by( 'recent_desc', '365d' ) );
		$this->assertStringContainsString( 'us.files_total DESC', Folders::order_by( 'recent_desc', 'all' ) );
	}

	/**
	 * Every fragment ends with the id tie-break: without it LIMIT/OFFSET
	 * drops and duplicates rows when many owners share a timestamp.
	 */
	public function test_every_order_fragment_breaks_ties_by_id(): void {
		foreach ( array_keys( Folders::sort_orders() ) as $key ) {
			$this->assertStringContainsString( 'roots.id ASC', Folders::order_by( (string) $key ) );
		}
	}

	/**
	 * Caller text never reaches the fragment.
	 */
	public function test_injected_sql_never_reaches_the_fragment(): void {
		$fragment = Folders::order_by( 'recent_desc; DROP TABLE wp_users' );

		$this->assertSame( Folders::order_by( 'recent_desc' ), $fragment );
		$this->assertStringNotContainsString( 'DROP', $fragment );
	}

	/**
	 * Windows are rolling days, and "all" means no predicate at all.
	 */
	public function test_window_cutoff_is_rolling_and_all_is_open(): void {
		$this->assertSame( '', Folders::range_cutoff( 'all' ) );
		$this->assertSame( '', Folders::range_cutoff( 'monthly' ) );

		$thirty = strtotime( Folders::range_cutoff( '30d' ) . ' UTC' );

		$this->assertNotFalse( $thirty );
		$this->assertEqualsWithDelta( time() - 30 * 86400, $thirty, 120 );
	}

	/**
	 * A missing or unknown range means the default window, never "no window":
	 * the tree counters are painted from this same parameter, and an absent
	 * value used to flip per-owner refreshes to "all" and zero the badge the
	 * list had just drawn.
	 */
	public function test_missing_range_falls_back_to_the_default_window(): void {
		$this->assertSame( '30d', Folders::normalize_range( '' ) );
		$this->assertSame( '30d', Folders::normalize_range( 'monthly' ) );
		$this->assertSame( 'all', Folders::normalize_range( 'all' ) );
		$this->assertSame( '7d', Folders::normalize_range( '7d' ) );
		$this->assertSame( '365d', Folders::normalize_range( '365d' ) );
	}
}