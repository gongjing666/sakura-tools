<?php
/**
 * Materialised file counts and byte totals for the virtual folder tree.
 *
 * Every read of the cabinet needs "how many files are under this folder, and
 * how big are they". Doing either with a GROUP BY over sufm_files costs O(files
 * of the owner) on every page view, which is invisible at a hundred files and
 * unusable at a hundred thousand. Both values therefore live on the folder row:
 * files_direct/bytes_direct are what sits in the folder itself,
 * files_total/bytes_total add every descendant. Reads are one indexed lookup;
 * writes pay at most one extra UPDATE per tree level.
 *
 * The counters are maintained in the same transaction as the file write and
 * repaired by Schema::backfill_folder_counts() on upgrade and by the nightly
 * sweep. A missed write path therefore shows up as drift that recount fixes,
 * never as a permanently wrong number.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Nboke\UserFiles\Services;

use Nboke\UserFiles\Repositories\Folders;
use Nboke\UserFiles\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the maintained counter columns on sufm_folders.
 */
final class Folder_Counters {

	/**
	 * Same ceiling the rest of the tree code uses.
	 */
	private const LIMIT = 64;

	/**
	 * One file became visible in a folder.
	 *
	 * @param int $owner_id  Owner.
	 * @param int $folder_id Folder (0 = root, which has no row to bump).
	 * @param int $bytes     Charged bytes of the file.
	 * @return void
	 */
	public static function file_added( int $owner_id, int $folder_id, int $bytes = 0 ): void {
		self::shift( $owner_id, $folder_id, 1, max( 0, $bytes ) );
	}

	/**
	 * One file left a folder (deleted, or moved elsewhere).
	 *
	 * @param int $owner_id  Owner.
	 * @param int $folder_id Folder.
	 * @param int $bytes     Charged bytes of the file.
	 * @return void
	 */
	public static function file_removed( int $owner_id, int $folder_id, int $bytes = 0 ): void {
		self::shift( $owner_id, $folder_id, -1, -1 * max( 0, $bytes ) );
	}

	/**
	 * One file moved between folders of the same owner.
	 *
	 * @param int $owner_id    Owner.
	 * @param int $from_folder Source.
	 * @param int $to_folder   Target.
	 * @param int $bytes       Charged bytes of the file.
	 * @return void
	 */
	public static function file_moved( int $owner_id, int $from_folder, int $to_folder, int $bytes = 0 ): void {
		if ( $from_folder === $to_folder ) {
			return;
		}

		self::shift( $owner_id, $from_folder, -1, -1 * max( 0, $bytes ) );
		self::shift( $owner_id, $to_folder, 1, max( 0, $bytes ) );
	}

	/**
	 * One file changed owner (media transfer or first adoption).
	 *
	 * @param int $from_owner  Previous owner.
	 * @param int $from_folder Previous folder.
	 * @param int $to_owner    New owner.
	 * @param int $to_folder   New folder.
	 * @param int $bytes       Charged bytes of the file.
	 * @return void
	 */
	public static function file_transferred( int $from_owner, int $from_folder, int $to_owner, int $to_folder, int $bytes = 0 ): void {
		if ( $from_owner === $to_owner ) {
			self::file_moved( $from_owner, $from_folder, $to_folder, $bytes );

			return;
		}

		self::shift( $from_owner, $from_folder, -1, -1 * max( 0, $bytes ) );
		self::shift( $to_owner, $to_folder, 1, max( 0, $bytes ) );
	}

	/**
	 * Adjust for a lifecycle change, counting only visible (active) files.
	 *
	 * @param object $row  File row (owner_id, folder_id, charged_bytes).
	 * @param string $from Previous lifecycle.
	 * @param string $to   New lifecycle.
	 * @return void
	 */
	public static function file_transition( object $row, string $from, string $to ): void {
		$was = 'active' === $from;
		$is  = 'active' === $to;

		if ( $was === $is ) {
			return;
		}

		$bytes = max( 0, (int) ( $row->charged_bytes ?? 0 ) );
		self::shift( (int) ( $row->owner_id ?? 0 ), (int) ( $row->folder_id ?? 0 ), $is ? 1 : -1, $is ? $bytes : -1 * $bytes );
	}

	/**
	 * The charged bytes of one file changed (sync reconciliation).
	 *
	 * @param int $owner_id  Owner.
	 * @param int $folder_id Folder.
	 * @param int $delta     New bytes minus old bytes.
	 * @return void
	 */
	public static function bytes_changed( int $owner_id, int $folder_id, int $delta ): void {
		if ( 0 === $delta ) {
			return;
		}

		self::shift( $owner_id, $folder_id, 0, $delta );
	}

	/**
	 * A folder moved under another parent: its whole subtree follows.
	 *
	 * The moved folder keeps its own totals; only the old and new ancestor chains
	 * change, by exactly the subtree totals.
	 *
	 * @param int $owner_id   Owner.
	 * @param int $folder_id  Moved folder.
	 * @param int $old_parent Old parent.
	 * @param int $new_parent New parent.
	 * @return void
	 */
	public static function folder_moved( int $owner_id, int $folder_id, int $old_parent, int $new_parent ): void {
		if ( $folder_id <= 0 || $old_parent === $new_parent ) {
			return;
		}

		$count = self::column( $owner_id, $folder_id, 'files_total' );
		$bytes = self::column( $owner_id, $folder_id, 'bytes_total' );

		if ( $count <= 0 && $bytes <= 0 ) {
			return;
		}

		self::bump_totals( $owner_id, self::chain( $owner_id, $old_parent ), -1 * $count, -1 * $bytes );
		self::bump_totals( $owner_id, self::chain( $owner_id, $new_parent ), $count, $bytes );
	}

	/**
	 * A folder was removed and its contents lifted to a parent.
	 *
	 * Files and child folders both move up, so a same-parent delete leaves every
	 * ancestor total untouched; only the parent's direct counters grow. A delete
	 * that lifts to a different parent shifts the subtree totals between chains.
	 *
	 * @param int $owner_id   Owner.
	 * @param int $folder_id  Removed folder.
	 * @param int $old_parent Old parent.
	 * @param int $new_parent Destination parent.
	 * @return void
	 */
	public static function folder_deleted( int $owner_id, int $folder_id, int $old_parent, int $new_parent ): void {
		if ( $folder_id <= 0 ) {
			return;
		}

		$direct_count = self::column( $owner_id, $folder_id, 'files_direct' );
		$total_count  = self::column( $owner_id, $folder_id, 'files_total' );
		$direct_bytes = self::column( $owner_id, $folder_id, 'bytes_direct' );
		$total_bytes  = self::column( $owner_id, $folder_id, 'bytes_total' );

		if ( $old_parent !== $new_parent && ( $total_count > 0 || $total_bytes > 0 ) ) {
			self::bump_totals( $owner_id, self::chain( $owner_id, $old_parent ), -1 * $total_count, -1 * $total_bytes );
			self::bump_totals( $owner_id, self::chain( $owner_id, $new_parent ), $total_count, $total_bytes );
		}

		if ( $new_parent > 0 && ( $direct_count > 0 || $direct_bytes > 0 ) ) {
			self::bump_direct( $owner_id, $new_parent, $direct_count, $direct_bytes );
		}
	}

	/**
	 * Pure diff for recount_owner(): no database access, so the arithmetic is
	 * unit-testable.
	 *
	 * @param array<int, int>                    $parents Folder id => parent id.
	 * @param array<int, int>                    $counts  Folder id => live files directly inside.
	 * @param array<int, int>                    $bytes   Folder id => charged bytes directly inside.
	 * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $stored Folder id => [ direct files, total files, direct bytes, total bytes ].
	 * @return array<int, array{0: int, 1: int, 2: int, 3: int}> Folder id => expected values that differ.
	 */
	public static function plan_recount( array $parents, array $counts, array $bytes, array $stored ): array {
		$total_counts = Folders::subtree_sums( $parents, $counts );
		$total_bytes  = Folders::subtree_sums( $parents, $bytes );
		$fix          = array();

		foreach ( $parents as $id => $parent ) {
			$want = array(
				(int) ( $counts[ $id ] ?? 0 ),
				(int) ( $total_counts[ $id ] ?? 0 ),
				(int) ( $bytes[ $id ] ?? 0 ),
				(int) ( $total_bytes[ $id ] ?? 0 ),
			);

			if ( $want !== ( $stored[ $id ] ?? array( -1, -1, -1, -1 ) ) ) {
				$fix[ (int) $id ] = $want;
			}
		}

		return $fix;
	}

	/**
	 * Recompute one owner's counters from the file ledger.
	 *
	 * @param int  $owner_id Owner.
	 * @param bool $write    Persist the differences.
	 * @return array<string, int> owner_id, folders, mismatched, fixed.
	 */
	public static function recount_owner( int $owner_id, bool $write = true ): array {
		global $wpdb;

		$out = array( 'owner_id' => $owner_id, 'folders' => 0, 'mismatched' => 0, 'fixed' => 0 );

		if ( $owner_id <= 0 ) {
			return $out;
		}

		$folders = Schema::table( 'folders' );
		$files   = Schema::table( 'files' );
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT id, parent_id, files_direct, files_total, bytes_direct, bytes_total FROM {$folders} WHERE owner_id=%d AND lifecycle='active'", $owner_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! is_array( $rows ) || ! $rows ) {
			return $out;
		}

		$counted = $wpdb->get_results( $wpdb->prepare( "SELECT folder_id, COUNT(*) AS total, COALESCE(SUM(charged_bytes),0) AS bytes FROM {$files} WHERE owner_id=%d AND lifecycle='active' GROUP BY folder_id", $owner_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counts  = array();
		$bytes   = array();

		foreach ( is_array( $counted ) ? $counted : array() as $row ) {
			$folder_id           = (int) $row->folder_id;
			$counts[ $folder_id ] = (int) $row->total;
			$bytes[ $folder_id ]  = (int) $row->bytes;
		}

		$parents = array();
		$stored  = array();

		foreach ( $rows as $row ) {
			$id             = (int) $row->id;
			$parents[ $id ] = (int) $row->parent_id;
			$stored[ $id ]  = array( (int) $row->files_direct, (int) $row->files_total, (int) $row->bytes_direct, (int) $row->bytes_total );
		}

		$fix = self::plan_recount( $parents, $counts, $bytes, $stored );

		$out['folders']    = count( $parents );
		$out['mismatched'] = count( $fix );

		if ( $write && $fix ) {
			$out['fixed'] = self::write_counts( $fix );
		}

		return $out;
	}

	/**
	 * Repair at most one owner per minute tick, a full pass per day.
	 *
	 * Skipped while the upgrade backfill is still running: that pass already
	 * walks every owner, and two writers would fight over the same rows.
	 *
	 * @return void
	 */
	public static function sweep(): void {
		if ( Schema::folder_counts_pending() ) {
			return;
		}

		$due = (int) get_option( 'sufm_folder_sweep_due', 0 );

		if ( $due > time() ) {
			return;
		}

		global $wpdb;

		$folders = Schema::table( 'folders' );
		$cursor  = (int) get_option( 'sufm_folder_sweep_cursor', 0 );
		$next    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(owner_id) FROM {$folders} WHERE lifecycle='active' AND owner_id > %d", $cursor ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $next <= 0 ) {
			update_option( 'sufm_folder_sweep_cursor', '0', false );
			update_option( 'sufm_folder_sweep_due', (string) ( time() + DAY_IN_SECONDS ), false );

			return;
		}

		self::recount_owner( $next, true );
		update_option( 'sufm_folder_sweep_cursor', (string) $next, false );
	}

	/**
	 * Apply deltas to a folder and its ancestor chain.
	 *
	 * @param int $owner_id   Owner.
	 * @param int $folder_id  Folder.
	 * @param int $count      Files delta.
	 * @param int $bytes      Bytes delta.
	 * @return void
	 */
	private static function shift( int $owner_id, int $folder_id, int $count, int $bytes ): void {
		if ( 0 === $count && 0 === $bytes ) {
			return;
		}

		if ( $owner_id <= 0 || $folder_id <= 0 ) {
			return; // Root files are not inside any folder row.
		}

		self::bump_direct( $owner_id, $folder_id, $count, $bytes );
		self::bump_totals( $owner_id, self::chain( $owner_id, $folder_id ), $count, $bytes );
	}

	/**
	 * Folder ids from the folder up to the root (self included).
	 *
	 * One small query per level, capped like every other tree walk; the default
	 * maximum depth is 8, so this is a handful of primary-key lookups.
	 *
	 * @param int $owner_id  Owner.
	 * @param int $folder_id Start folder.
	 * @return array<int, int>
	 */
	private static function chain( int $owner_id, int $folder_id ): array {
		global $wpdb;

		$folders = Schema::table( 'folders' );
		$ids     = array();
		$seen    = array();
		$cursor  = $folder_id;
		$depth   = 0;

		while ( $cursor > 0 && $depth < self::LIMIT && ! isset( $seen[ $cursor ] ) ) {
			$seen[ $cursor ] = true;
			$ids[]           = $cursor;
			$depth++;
			$parent          = $wpdb->get_var( $wpdb->prepare( "SELECT parent_id FROM {$folders} WHERE id=%d AND owner_id=%d", $cursor, $owner_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( null === $parent ) {
				break;
			}

			$cursor = (int) $parent;
		}

		return $ids;
	}

	/**
	 * Add deltas to the direct counters without letting unsigned columns underflow.
	 *
	 * @param int $owner_id  Owner.
	 * @param int $folder_id Folder.
	 * @param int $count     Files delta.
	 * @param int $bytes     Bytes delta.
	 * @return void
	 */
	private static function bump_direct( int $owner_id, int $folder_id, int $count, int $bytes ): void {
		if ( 0 === $count && 0 === $bytes ) {
			return;
		}

		global $wpdb;

		$folders = Schema::table( 'folders' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$folders} SET files_direct = GREATEST(0, CAST(files_direct AS SIGNED) + %d), bytes_direct = GREATEST(0, CAST(bytes_direct AS SIGNED) + %d) WHERE id=%d AND owner_id=%d", $count, $bytes, $folder_id, $owner_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Add deltas to the subtree counters for a chain, locking rows in id order.
	 *
	 * @param int        $owner_id Owner.
	 * @param array<int> $ids      Folder ids.
	 * @param int        $count    Files delta.
	 * @param int        $bytes    Bytes delta.
	 * @return void
	 */
	private static function bump_totals( int $owner_id, array $ids, int $count, int $bytes ): void {
		if ( ! $ids || ( 0 === $count && 0 === $bytes ) ) {
			return;
		}

		global $wpdb;

		$folders = Schema::table( 'folders' );
		$marks   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$params  = array_merge( array( $count, $bytes, $owner_id ), array_map( 'intval', $ids ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$folders} SET files_total = GREATEST(0, CAST(files_total AS SIGNED) + %d), bytes_total = GREATEST(0, CAST(bytes_total AS SIGNED) + %d) WHERE owner_id=%d AND id IN ({$marks}) ORDER BY id", ...$params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	}

	/**
	 * One whitelisted counter column for a folder.
	 *
	 * @param int    $owner_id  Owner.
	 * @param int    $folder_id Folder.
	 * @param string $column    files_direct|files_total|bytes_direct|bytes_total.
	 * @return int
	 */
	private static function column( int $owner_id, int $folder_id, string $column ): int {
		global $wpdb;

		if ( ! in_array( $column, array( 'files_direct', 'files_total', 'bytes_direct', 'bytes_total' ), true ) ) {
			return 0;
		}

		$folders = Schema::table( 'folders' );

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM {$folders} WHERE id=%d AND owner_id=%d", $folder_id, $owner_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Persist a batch of { id => [ files_direct, files_total, bytes_direct, bytes_total ] } fixes.
	 *
	 * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $fix Rows to write.
	 * @return int Rows written.
	 */
	private static function write_counts( array $fix ): int {
		global $wpdb;

		if ( ! $fix ) {
			return 0;
		}

		$folders = Schema::table( 'folders' );
		$tmp     = 'sufm_counts_tmp';
		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$tmp}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ready = $wpdb->query( "CREATE TEMPORARY TABLE {$tmp} (id bigint(20) unsigned NOT NULL PRIMARY KEY, files_direct int(10) unsigned NOT NULL, files_total int(10) unsigned NOT NULL, bytes_direct bigint(20) unsigned NOT NULL, bytes_total bigint(20) unsigned NOT NULL) ENGINE=InnoDB" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $ready ) {
			// Some hosts withhold CREATE TEMPORARY TABLES; fall back to row updates.
			foreach ( $fix as $id => $row ) {
				$wpdb->update( $folders, array( 'files_direct' => (int) $row[0], 'files_total' => (int) $row[1], 'bytes_direct' => (int) $row[2], 'bytes_total' => (int) $row[3] ), array( 'id' => (int) $id ), array( '%d', '%d', '%d', '%d' ), array( '%d' ) );
			}

			return count( $fix );
		}

		$values = array();

		foreach ( $fix as $id => $row ) {
			$values[] = '(' . (int) $id . ',' . (int) $row[0] . ',' . (int) $row[1] . ',' . (int) $row[2] . ',' . (int) $row[3] . ')';

			if ( count( $values ) >= 500 ) {
				$wpdb->query( "INSERT INTO {$tmp} (id, files_direct, files_total, bytes_direct, bytes_total) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$values = array();
			}
		}

		if ( $values ) {
			$wpdb->query( "INSERT INTO {$tmp} (id, files_direct, files_total, bytes_direct, bytes_total) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$wpdb->query( "UPDATE {$folders} f INNER JOIN {$tmp} t ON t.id = f.id SET f.files_direct = t.files_direct, f.files_total = t.files_total, f.bytes_direct = t.bytes_direct, f.bytes_total = t.bytes_total" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TEMPORARY TABLE {$tmp}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return count( $fix );
	}
}
