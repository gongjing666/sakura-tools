<?php
/**
 * Folder counter reconciliation arithmetic.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Nboke\UserFiles\Services\Folder_Counters;

/**
 * recount_owner() must repair drift without touching correct rows.
 */
final class UserFilesFolderCountersTest extends TestCase {

	/**
	 * 嵌套1 (1 file / 100 B) -> 嵌套2 (2 / 300 B) -> 嵌套3 (2 / 600 B).
	 */
	public function test_recount_fills_nested_totals(): void {
		$fix = Folder_Counters::plan_recount(
			array( 11 => 0, 12 => 11, 13 => 12 ),
			array( 11 => 1, 12 => 2, 13 => 2 ),
			array( 11 => 100, 12 => 300, 13 => 600 ),
			array( 11 => array( 0, 0, 0, 0 ), 12 => array( 0, 0, 0, 0 ), 13 => array( 0, 0, 0, 0 ) )
		);

		$this->assertSame(
			array( 11 => array( 1, 5, 100, 1000 ), 12 => array( 2, 4, 300, 900 ), 13 => array( 2, 2, 600, 600 ) ),
			$fix
		);
	}

	/**
	 * A cabinet whose counters already match is left alone.
	 */
	public function test_matching_rows_produce_no_diff(): void {
		$fix = Folder_Counters::plan_recount(
			array( 1 => 0, 2 => 1 ),
			array( 1 => 1, 2 => 3 ),
			array( 1 => 100, 2 => 900 ),
			array( 1 => array( 1, 4, 100, 1000 ), 2 => array( 3, 3, 900, 900 ) )
		);

		$this->assertSame( array(), $fix );
	}

	/**
	 * Only the drifted ancestor is written; the correct child stays untouched.
	 */
	public function test_single_count_drift_is_repaired_alone(): void {
		$fix = Folder_Counters::plan_recount(
			array( 1 => 0, 2 => 1 ),
			array( 1 => 1, 2 => 3 ),
			array( 1 => 100, 2 => 900 ),
			array( 1 => array( 1, 3, 100, 1000 ), 2 => array( 3, 3, 900, 900 ) )
		);

		$this->assertSame( array( 1 => array( 1, 4, 100, 1000 ) ), $fix );
	}

	/**
	 * Bytes drift independently of the counts and are repaired the same way.
	 */
	public function test_byte_drift_is_detected(): void {
		$fix = Folder_Counters::plan_recount(
			array( 1 => 0, 2 => 1 ),
			array( 1 => 1, 2 => 3 ),
			array( 1 => 100, 2 => 900 ),
			array( 1 => array( 1, 4, 100, 500 ), 2 => array( 3, 3, 900, 900 ) )
		);

		$this->assertSame( array( 1 => array( 1, 4, 100, 1000 ) ), $fix );
	}

	/**
	 * A folder with no files of its own still reports its children.
	 */
	public function test_zero_direct_still_reports_children(): void {
		$fix = Folder_Counters::plan_recount(
			array( 1 => 0, 2 => 1 ),
			array( 2 => 3 ),
			array( 2 => 900 ),
			array( 1 => array( 0, 0, 0, 0 ), 2 => array( 3, 3, 900, 900 ) )
		);

		$this->assertSame( array( 1 => array( 0, 3, 0, 900 ) ), $fix );
	}

	/**
	 * No folders means nothing to reconcile.
	 */
	public function test_empty_cabinet_is_a_no_op(): void {
		$this->assertSame( array(), Folder_Counters::plan_recount( array(), array(), array(), array() ) );
	}
}
