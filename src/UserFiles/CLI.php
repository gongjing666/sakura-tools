<?php
/**
 * WP-CLI commands for the user file space.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Nboke\UserFiles;

use Sakura\ImageOptimizer\Support\Boundary;

defined( 'ABSPATH' ) || exit;

/**
 * Inspect and drive the file-space workers.
 *
 * ## EXAMPLES
 *
 *     wp sufm status
 *     wp sufm tick
 *     wp sufm reconcile
 */
final class CLI {

	/**
	 * Service graph.
	 *
	 * @var array<string, object>|null
	 */
	private static ?array $services = null;

	/**
	 * Return the shared service graph.
	 *
	 * @return array<string, object>
	 */
	private static function services(): array {
		if ( null === self::$services ) {
			self::$services = ( new Module() )->services();
		}

		return self::$services;
	}

	/**
	 * Print schema state, queue depth and outbox backlog.
	 *
	 * @return void
	 */
	public function status(): void {
		Boundary::cli( 'user-files/cli/status', fn() => $this->status_command() );
	}

	/**
	 * Execute the status command body.
	 */
	private function status_command(): void {
		global $wpdb;

		Schema::maybe_install();

		$services = self::services();
		$requests = $services['requests'];

		$reconcile = \Nboke\UserFiles\Services\Space_Store::instance()->reconcile_state();

		$rows = array(
			'schema'       => (string) get_option( Schema::VERSION_OPTION, '' ),
			'pending'      => (string) $requests->count( 0, Repositories\Requests::PENDING ),
			'approved'     => (string) $requests->count( 0, Repositories\Requests::APPROVED ),
			'queued'       => (string) $requests->count( 0, Repositories\Requests::QUEUED ),
			'executing'    => (string) $requests->count( 0, Repositories\Requests::EXECUTING ),
			'jobs'         => (string) (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'jobs' ) . " WHERE state IN ('queued','running')" ),
			'next_tick'    => (string) (int) wp_next_scheduled( Module::TICK ),
			'outbox_due'   => (string) count( $services['outbox']->due( 100 ) ),
			'tables'       => (string) count( Schema::tables() ),
			'recon_last'   => (string) $reconcile['last_success'],
			'recon_next'   => (string) $reconcile['next_attempt'],
			'recon_failed' => (string) $reconcile['failures'],
		);

		$width = 12;
		foreach ( $rows as $label => $value ) {
			\WP_CLI::line( str_pad( $label, $width ) . ' ' . $value );
		}
	}

	/**
	 * Run one worker tick synchronously.
	 *
	 * ## OPTIONS
	 *
	 * [--budget=<n>]
	 * : Maximum job attempts in this tick. Default 40.
	 *
	 * @param array<string, mixed> $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function tick( array $args, array $assoc_args ): void {
		Boundary::cli( 'user-files/cli/tick', fn() => $this->tick_command( $args, $assoc_args ) );
	}

	/**
	 * Execute the tick command body.
	 *
	 * @param array<string, mixed> $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 */
	private function tick_command( array $args, array $assoc_args ): void {
		$budget   = isset( $assoc_args['budget'] ) ? max( 1, (int) $assoc_args['budget'] ) : 40;
		$services = self::services();

		Schema::maybe_install();

		$reclaimed = $services['quota']->reclaim_expired();
		$processed = $services['executor']->tick( $budget );
		$sent      = $services['notifier']->deliver_due( 20 );

		\WP_CLI::success( sprintf( 'leases=%d processed=%d notified=%d', $reclaimed, $processed, $sent ) );
	}

	/**
	 * Recompute every owner's used bytes from the file ledger.
	 *
	 * @return void
	 */
	public function reconcile(): void {
		Boundary::cli( 'user-files/cli/reconcile', fn() => $this->reconcile_command() );
	}

	/**
	 * Execute the reconcile command body.
	 */
	private function reconcile_command(): void {
		global $wpdb;

		$usage = Schema::table( 'usage' );
		$files = Schema::table( 'files' );

		$owners = $wpdb->get_results( "SELECT owner_id, COALESCE(SUM(charged_bytes),0) AS bytes FROM {$files} WHERE lifecycle <> 'purged' GROUP BY owner_id", ARRAY_A );

		$fixed = 0;
		foreach ( (array) $owners as $row ) {
			$owner_id = (int) $row['owner_id'];
			$bytes    = (int) $row['bytes'];

			$services = self::services();
			$services['quota']->ensure( $owner_id );

			$current = (int) $wpdb->get_var( $wpdb->prepare( "SELECT used_bytes FROM {$usage} WHERE owner_id = %d", $owner_id ) );
			if ( $current === $bytes ) {
				continue;
			}

			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$usage} SET used_bytes = %d, revision = revision + 1 WHERE owner_id = %d",
					$bytes,
					$owner_id
				)
			);

			$fixed++;
		}

		\WP_CLI::success( sprintf( 'reconciled %d owner(s)', $fixed ) );
	}

	/**
	 * Recompute the maintained per-folder counters.
	 *
	 * ## OPTIONS
	 *
	 * [--owner=<id>]
	 * : Only this owner.
	 *
	 * [--all]
	 * : Walk every owner with live folders, not just the first batch.
	 *
	 * [--batch=<n>]
	 * : Owners per page. Default 100.
	 *
	 * [--dry-run]
	 * : Report drift without writing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sufm recount --owner=2
	 *     wp sufm recount --all --batch=200
	 *
	 * @param array<string, mixed> $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function recount( array $args, array $assoc_args ): void {
		Boundary::cli( 'user-files/cli/recount', fn() => $this->recount_command( $args, $assoc_args ) );
	}

	/**
	 * Execute the recount command body.
	 *
	 * @param array<string, mixed> $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 */
	private function recount_command( array $args, array $assoc_args ): void {
		global $wpdb;

		Schema::maybe_install();

		$folders = Schema::table( 'folders' );
		$write   = empty( $assoc_args['dry-run'] );
		$batch   = isset( $assoc_args['batch'] ) ? max( 1, min( 1000, (int) $assoc_args['batch'] ) ) : 100;
		$all     = ! empty( $assoc_args['all'] );
		$owners  = array();

		if ( isset( $assoc_args['owner'] ) ) {
			$owners = array( (int) $assoc_args['owner'] );
		} else {
			$after = 0;

			do {
				$page = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT owner_id FROM {$folders} WHERE lifecycle='active' AND owner_id > %d ORDER BY owner_id ASC LIMIT %d", $after, $batch ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$got  = count( $page );

				foreach ( $page as $owner_id ) {
					$owners[] = $owner_id;
					$after    = $owner_id;
				}
			} while ( $all && $got === $batch );
		}

		$total = array( 'owners' => 0, 'folders' => 0, 'mismatched' => 0, 'fixed' => 0 );

		foreach ( $owners as $owner_id ) {
			$result = \Nboke\UserFiles\Services\Folder_Counters::recount_owner( $owner_id, $write );

			$total['owners']++;
			$total['folders']    += (int) $result['folders'];
			$total['mismatched'] += (int) $result['mismatched'];
			$total['fixed']      += (int) $result['fixed'];

			if ( $result['mismatched'] > 0 ) {
				\WP_CLI::log( sprintf( 'owner %d: folders=%d mismatched=%d fixed=%d', $owner_id, $result['folders'], $result['mismatched'], $result['fixed'] ) );
			}
		}

		\WP_CLI::success( sprintf( 'owners=%d folders=%d mismatched=%d fixed=%d%s', $total['owners'], $total['folders'], $total['mismatched'], $total['fixed'], $write ? '' : ' (dry run)' ) );
	}

	/**
	 * Audit or backfill legacy space grants.
	 *
	 * Rows written before 1.24 stored every order as source/channel "points" and
	 * zeroed order_id, order_num, price and points. The grant key still contains
	 * the order number, so the missing fields can be restored from the theme order.
	 * Capacity, expiry, state, label and grant_key are never changed.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Write the missing order fields. Without this flag the command is a dry run.
	 *
	 * [--limit=<n>]
	 * : Maximum grant rows to inspect. Default 100.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt used with --apply.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sufm grants
	 *     wp sufm grants --apply --yes
	 *
	 * @param array<string, mixed> $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function grants( array $args, array $assoc_args ): void {
		Boundary::cli( 'user-files/cli/grants', fn() => $this->grants_command( $args, $assoc_args ) );
	}

	/**
	 * Execute the grants command body.
	 *
	 * @param array<string, mixed> $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 */
	private function grants_command( array $args, array $assoc_args ): void {
		$apply = isset( $assoc_args['apply'] );
		$limit = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 100;

		if ( $apply ) {
			\WP_CLI::confirm(
				__( '将回填历史授权的订单字段（不改容量、有效期、状态和 grant_key）。继续？', 'sakura-imgopt' ),
				$assoc_args
			);
		}

		$result = \Nboke\UserFiles\Services\Space_Store::instance()->audit_legacy_order_grants( $apply, $limit );

		if ( empty( $result['ready'] ) ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: database error */
					__( '审计失败：%s', 'sakura-imgopt' ),
					'' !== (string) $result['error'] ? (string) $result['error'] : __( '授权表不可用', 'sakura-imgopt' )
				)
			);
		}

		if ( array() === $result['items'] ) {
			\WP_CLI::log( __( '没有发现需要审计的历史订单授权。', 'sakura-imgopt' ) );
		} else {
			foreach ( $result['items'] as $item ) {
				\WP_CLI::log(
					sprintf(
						'#%1$d %2$s owner=%3$d order=%4$s status=%5$s %6$s',
						(int) $item['grant_id'],
						(string) $item['grant_key'],
						(int) $item['owner_id'],
						'' !== (string) $item['order_num'] ? (string) $item['order_num'] : '-',
						(string) $item['status'],
						(string) $item['message']
					)
				);
			}
		}

		$summary = sprintf(
			'candidates=%d pending=%d filled=%d skipped=%d',
			(int) $result['candidates'],
			(int) $result['pending'],
			(int) $result['filled'],
			(int) $result['skipped']
		);

		if ( $result['dry_run'] ) {
			\WP_CLI::success( $summary . ' (dry run)' );
			return;
		}

		\WP_CLI::success( $summary );
	}

	/**
	 * Deliver pending theme notifications.
	 *
	 * @param array<string, mixed> $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function notify( array $args, array $assoc_args ): void {
		Boundary::cli( 'user-files/cli/notify', fn() => $this->notify_command( $args, $assoc_args ) );
	}

	/**
	 * Execute the notify command body.
	 *
	 * @param array<string, mixed> $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 */
	private function notify_command( array $args, array $assoc_args ): void {
		$limit = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 20;
		$sent  = self::services()['notifier']->deliver_due( $limit );

		\WP_CLI::success( sprintf( 'delivered %d notification(s)', $sent ) );
	}

	/**
	 * Fill derived columns (mime_group) for rows written before they existed.
	 *
	 * Safe to re-run: it only touches rows whose column is still empty.
	 *
	 * @return void
	 */
	public function backfill(): void {
		Boundary::cli( 'user-files/cli/backfill', fn() => $this->backfill_command() );
	}

	/**
	 * Execute the backfill command body.
	 */
	private function backfill_command(): void {
		$groups = 0;
		$tokens = 0;

		for ( $i = 0; $i < 1000; $i++ ) {
			$done = Repositories\Files::backfill_mime_group( 1000 );
			if ( 0 === $done ) {
				break;
			}
			$groups += $done;
		}

		for ( $i = 0; $i < 1000; $i++ ) {
			$done = Repositories\Files::backfill_tokens( 500 );
			if ( 0 === $done ) {
				break;
			}
			$tokens += $done;
		}

		\WP_CLI::success( sprintf( 'mime_group=%d row(s), tokens=%d row(s)', $groups, $tokens ) );
	}
}
