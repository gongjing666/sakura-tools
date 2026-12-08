<?php
/**
 * Shared read-only state for the three lottery admin pages.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Admin;

use Sakura\ImageOptimizer\Zibll\Lottery\Context;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;

/**
 * Counters and settings surfaced as label/value rows.
 */
final class State {

	/**
	 * Build state rows for the center page.
	 *
	 * @return array<string,mixed>
	 */
	public static function center(): array {
		$ctx = self::context();
		if ( ! $ctx ) {
			return self::default_center();
		}

		$state = self::counters( $ctx );

		return array(
			'enabled'  => $ctx->settings()->bool( 'lottery_enabled' ),
			'schema'   => (string) get_option( \Sakura\ImageOptimizer\Zibll\Lottery\Schema::VERSION_OPTION, '' ),
			'snapshot' => $state['snapshot'],
			'requests' => $state['requests'],
			'settled'  => $state['settled'],
			'prizes'   => $state['prizes'],
			'cost_type' => (string) $ctx->settings()->string( 'lottery_cost_type' ),
			'cost_wheel' => (float) $ctx->settings()->float( 'lottery_wheel_cost' ),
			'limits'   => array(
				'user_2s'         => $ctx->settings()->int( 'lottery_limit_user_2s' ),
				'user_minute'     => $ctx->settings()->int( 'lottery_limit_user_minute' ),
				'ip_minute'       => $ctx->settings()->int( 'lottery_limit_ip_minute' ),
				'campaign_second' => $ctx->settings()->int( 'lottery_limit_campaign_second' ),
				'global_second'   => $ctx->settings()->int( 'lottery_limit_global_second' ),
				'concurrency'     => $ctx->settings()->int( 'lottery_limit_concurrency' ),
			),
			'budgets'  => array(
				'points'  => $ctx->settings()->float( 'lottery_budget_daily_points' ),
				'balance' => $ctx->settings()->float( 'lottery_budget_daily_balance' ),
			),
			'campaign' => $ctx->settings()->window(),
			'copy'     => array(
				'notice' => (string) $ctx->settings()->string( 'lottery_notice' ),
				'rules'  => (string) $ctx->settings()->string( 'lottery_rules' ),
			),
		);
	}

	/**
	 * Build a Context when a real wpdb exists.
	 *
	 * @return Context|null
	 */
	private static function context(): ?Context {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		return Context::create( $wpdb );
	}

	/**
	 * Counters, tolerating a missing schema.
	 *
	 * @param Context $ctx Context.
	 * @return array<string,int>
	 */
	private static function counters( Context $ctx ): array {
		$out = self::empty_state();
		$requests = $ctx->schema()->table( 'requests' );
		if ( ! Schema::runtime_ready() && ! self::table_exists( $ctx, $requests ) ) {
			return $out;
		}

		$campaigns = $ctx->schema()->table( 'campaigns' );
		$prizes    = $ctx->schema()->table( 'prize_catalog' );
		$items     = $ctx->schema()->table( 'pool_items' );
		$buckets   = $ctx->schema()->table( 'inventory_buckets' );
		$tiles     = $ctx->schema()->table( 'board_tiles' );
		$row       = $ctx->db()->get_row(
			"SELECT (SELECT COUNT(*) FROM {$requests}) AS requests, (SELECT COUNT(*) FROM {$requests} WHERE request_status='settled') AS settled, (SELECT current_snapshot_id FROM {$campaigns} WHERE status='active' LIMIT 1) AS snapshot, (SELECT COUNT(*) FROM {$prizes} WHERE status=1) AS prizes, (SELECT COUNT(*) FROM {$items} WHERE status=1) AS items, (SELECT COUNT(*) FROM {$buckets}) AS buckets, (SELECT COUNT(*) FROM {$tiles} WHERE status=1) AS tiles"
		);
		if ( $row ) {
			$out['requests'] = (int) $row->requests;
			$out['settled']  = (int) $row->settled;
			$out['snapshot'] = (int) $row->snapshot;
			$out['prizes']   = (int) $row->prizes;
			$out['items']    = (int) $row->items;
			$out['buckets']  = (int) $row->buckets;
			$out['tiles']    = (int) $row->tiles;
		}

		return $out;
	}

	/**
	 * Empty counters.
	 *
	 * @return array<string,int>
	 */
	private static function empty_state(): array {
		return array(
			'requests' => 0,
			'settled'  => 0,
			'snapshot' => 0,
			'prizes'   => 0,
			'items'    => 0,
			'buckets'  => 0,
			'tiles'    => 0,
		);
	}

	/**
	 * Full center shape for the no-database case (payload contract tests).
	 *
	 * @return array<string,mixed>
	 */
	private static function default_center(): array {
		return array(
			'enabled'   => false,
			'schema'    => '',
			'snapshot'  => 0,
			'requests'  => 0,
			'settled'   => 0,
			'prizes'    => 0,
			'cost_type' => 'points',
			'cost_wheel' => 0.0,
			'limits'    => array(
				'user_2s'         => 0,
				'user_minute'     => 0,
				'ip_minute'       => 0,
				'campaign_second' => 0,
				'global_second'   => 0,
				'concurrency'     => 0,
			),
			'budgets'   => array( 'points' => 0.0, 'balance' => 0.0 ),
			'campaign'  => array( 'start' => '', 'end' => '' ),
			'copy'      => array( 'notice' => '', 'rules' => '' ),
		);
	}

	/**
	 * Does the table exist?
	 *
	 * @param Context $ctx   Context.
	 * @param string  $table Table.
	 * @return bool
	 */
	private static function table_exists( Context $ctx, string $table ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=%s', $table ) );
	}
}
