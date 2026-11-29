<?php
/**
 * Sorting for the recent-history table.
 */

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Admin\History_Sort;

final class HistorySortTest extends TestCase {

	public function test_unknown_keys_and_directions_fall_back_to_time_descending(): void {
		$this->assertSame(
			array( 'key' => 'time', 'dir' => 'desc' ),
			History_Sort::normalize( 'not-a-column', 'sideways' )
		);
	}

	public function test_time_ascending_puts_the_oldest_first(): void {
		$rows = array(
			array( 'time' => '2026-01-02 10:00:00' ),
			array( 'time' => '2026-01-01 10:00:00' ),
		);
		$sorted = History_Sort::sort( $rows, 'time', 'asc', static fn (): string => '' );
		$this->assertSame( '2026-01-01 10:00:00', $sorted[0]['time'] );
	}

	public function test_size_sorts_by_the_amount_saved(): void {
		$rows = array(
			array( 'source_size' => 50, 'target_size' => 10 ),
			array( 'source_size' => 100, 'target_size' => 20 ),
		);
		$sorted = History_Sort::sort( $rows, 'size', 'desc', static fn (): string => '' );
		$this->assertSame( 100, $sorted[0]['source_size'] );
	}

	public function test_status_sorts_by_the_saved_percentage(): void {
		$rows = array(
			array( 'status' => 'success', 'ratio' => 20.0 ),
			array( 'status' => 'success', 'ratio' => 80.0 ),
			array( 'status' => 'success', 'ratio' => 40.0 ),
		);
		$desc = History_Sort::sort( $rows, 'status', 'desc', static fn (): string => '' );
		$asc  = History_Sort::sort( $rows, 'status', 'asc', static fn (): string => '' );
		$this->assertSame( 80.0, $desc[0]['ratio'] );
		$this->assertSame( 20.0, $desc[2]['ratio'] );
		$this->assertSame( 20.0, $asc[0]['ratio'] );
		$this->assertSame( 80.0, $asc[2]['ratio'] );
	}

	public function test_status_recomputes_the_percentage_when_ratio_is_missing(): void {
		$rows = array(
			array( 'source_size' => 1000, 'target_size' => 500 ),
			array( 'source_size' => 1000, 'target_size' => 100 ),
		);
		$sorted = History_Sort::sort( $rows, 'status', 'desc', static fn (): string => '' );
		$this->assertSame( 100, $sorted[0]['target_size'] );
	}

	public function test_format_and_engine_are_not_sortable(): void {
		foreach ( array( 'format', 'engine' ) as $key ) {
			$this->assertSame(
				array( 'key' => 'time', 'dir' => 'asc' ),
				History_Sort::normalize( $key, 'asc' )
			);
		}
	}

	public function test_ties_keep_the_repository_order(): void {
		$rows = array(
			array( 'status' => 'success', 'ratio' => 10.0, 'time' => '2026-01-03 10:00:00' ),
			array( 'status' => 'success', 'ratio' => 10.0, 'time' => '2026-01-02 10:00:00' ),
		);
		$sorted = History_Sort::sort( $rows, 'status', 'desc', static fn (): string => '' );
		$this->assertSame( '2026-01-03 10:00:00', $sorted[0]['time'] );
	}
}