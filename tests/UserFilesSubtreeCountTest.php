<?php
/**
 * Recursive cabinet counts.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Nboke\UserFiles\Repositories\Folders;

/**
 * A folder badge must count the whole subtree, not just its own files.
 *
 * The front card used to show the direct-only number because the SQL folded
 * the count into the child listing. The sum now happens in PHP from one
 * skeleton read, so these cases pin the arithmetic without a database.
 */
final class UserFilesSubtreeCountTest extends TestCase {

	/**
	 * 嵌套1 (1 file) -> 嵌套2 (2 files) -> 嵌套3 (2 files): the root says 5.
	 */
	public function test_nested_folders_report_the_whole_subtree(): void {
		$totals = Folders::subtree_totals(
			array( 11 => 0, 12 => 11, 13 => 12 ),
			array( 11 => 1, 12 => 2, 13 => 2 )
		);

		$this->assertSame( 5, $totals[11] );
		$this->assertSame( 4, $totals[12] );
		$this->assertSame( 2, $totals[13] );
	}

	/**
	 * A folder that only holds other folders still reports their files.
	 */
	public function test_folder_without_files_of_its_own_inherits_children(): void {
		$totals = Folders::subtree_totals(
			array( 1 => 0, 2 => 1, 3 => 2 ),
			array( 3 => 3 )
		);

		$this->assertSame( 3, $totals[1] );
		$this->assertSame( 3, $totals[2] );
		$this->assertSame( 3, $totals[3] );
	}

	/**
	 * Folders with no files anywhere report zero instead of a missing key.
	 */
	public function test_empty_folders_report_zero(): void {
		$totals = Folders::subtree_totals( array( 1 => 0, 2 => 1 ), array() );

		$this->assertSame( 0, $totals[1] );
		$this->assertSame( 0, $totals[2] );
	}

	/**
	 * A corrupted parent cycle terminates instead of recursing forever.
	 */
	public function test_parent_cycle_terminates(): void {
		$totals = Folders::subtree_totals(
			array( 1 => 2, 2 => 1 ),
			array( 1 => 1, 2 => 2 )
		);

		$this->assertArrayHasKey( 1, $totals );
		$this->assertArrayHasKey( 2, $totals );
		$this->assertIsInt( $totals[1] );
		$this->assertIsInt( $totals[2] );
	}

	/**
	 * The depth guard bounds a pathologically deep chain.
	 */
	public function test_deep_chain_still_returns(): void {
		$parents = array();
		$direct  = array();

		for ( $id = 1; $id <= 100; $id++ ) {
			$parents[ $id ] = $id - 1;
			$direct[ $id ]  = 1;
		}

		$totals = Folders::subtree_totals( $parents, $direct );

		$this->assertSame( 1, $totals[100] );
		$this->assertGreaterThan( 1, $totals[1] );
		$this->assertLessThanOrEqual( 100, $totals[1] );
	}
}
