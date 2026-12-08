<?php
/**
 * Lottery behavior baseline for zibll-site-enhance 2.66.1.
 *
 * Run on a demo site only:
 *   wp --path=/path/to/demo-wordpress --allow-root eval-file bin/lottery-baseline.php
 *
 * Snapshots zse_options and inventory buckets, runs ordered scenarios, restores
 * both in a finally block, and prints a JSON report.
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, 'Run through wp eval-file.' . PHP_EOL );
	exit( 1 );
}

$lottery_baseline_host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
$lottery_baseline_expected = (string) getenv( 'LOTTERY_BASELINE_HOST' );
$lottery_baseline_allow = (string) getenv( 'LOTTERY_BASELINE_ALLOW' );
if ( '' === $lottery_baseline_expected || $lottery_baseline_expected !== $lottery_baseline_host || '1' !== $lottery_baseline_allow || ! class_exists( 'ZSE_Lottery_Service' ) ) {
	fwrite( STDERR, 'Refusing to run the legacy baseline: set LOTTERY_BASELINE_HOST and LOTTERY_BASELINE_ALLOW=1 on a demo site only.' . PHP_EOL );
	exit( 2 );
}

$GLOBALS['lb_results']     = array();
$GLOBALS['lb_opt_file']    = '/tmp/lottery-baseline-options.json';
$GLOBALS['lb_bucket_file'] = '/tmp/lottery-baseline-buckets.json';

function lb_add( $name, $pass, $detail ) {
	$GLOBALS['lb_results'][] = array( 'name' => $name, 'pass' => (bool) $pass, 'detail' => $detail );
}

function lb_draw( $uid, $game, $uuid ) {
	$r = ZSE_Lottery_Service::draw( $uid, $game, $uuid );
	if ( is_wp_error( $r ) ) {
		return array( 'ok' => false, 'code' => $r->get_error_code(), 'message' => $r->get_error_message() );
	}
	return array( 'ok' => true, 'data' => $r );
}

function lb_points( $uid ) {
	return function_exists( 'zibpay_get_user_points' ) ? (int) zibpay_get_user_points( $uid ) : -1;
}

function lb_count( $sql, $arg ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( $sql, $arg ) );
}

$uid = 0;
$opt_backup = get_option( 'zse_options', array() );
file_put_contents( $GLOBALS['lb_opt_file'], wp_json_encode( $opt_backup ) );

global $wpdb;
$tables = ZSE_Lottery_DB::tables();
$bucket_backup = $wpdb->get_results( "SELECT id,stock_remaining,stock_total FROM {$tables['inventory_buckets']}", ARRAY_A );
file_put_contents( $GLOBALS['lb_bucket_file'], wp_json_encode( $bucket_backup ) );
$budget_backup = $wpdb->get_results( "SELECT * FROM {$tables['budget_counters']}", ARRAY_A );

try {
	$user = get_user_by( 'login', 'lottery_probe' );
	if ( $user ) {
		$uid = (int) $user->ID;
	} else {
		$uid = (int) wp_insert_user(
			array(
				'user_login' => 'lottery_probe',
				'user_pass'  => wp_generate_password( 32 ),
				'user_email' => 'lottery_probe@example.invalid',
				'role'       => 'subscriber',
			)
		);
	}
	wp_set_current_user( $uid );
	update_user_meta( $uid, 'points', 100 );
	delete_user_meta( $uid, 'points_record' );

	$wpdb->query( $wpdb->prepare( "DELETE FROM {$tables['daily']} WHERE user_id=%d", $uid ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$tables['states']} WHERE user_id=%d", $uid ) );
	$probe_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$tables['requests']} WHERE user_id=%d", $uid ) );
	if ( $probe_ids ) {
		$in = implode( ',', array_map( 'absint', $probe_ids ) );
		$wpdb->query( "DELETE FROM {$tables['request_events']} WHERE request_id IN ({$in})" );
		$wpdb->query( "DELETE FROM {$tables['grants']} WHERE request_id IN ({$in})" );
		$wpdb->query( "DELETE FROM {$tables['claims']} WHERE request_id IN ({$in})" );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$tables['requests']} WHERE user_id=%d", $uid ) );
	}

	zse_update_options(
		array(
			'lottery_enabled'              => 1,
			'lottery_wheel_enabled'        => 1,
			'lottery_scratch_enabled'      => 1,
			'lottery_dice_enabled'         => 1,
			'lottery_start_at'             => '',
			'lottery_end_at'               => '',
			'lottery_daily_free_times'     => 1,
			'lottery_cost_type'            => 'points',
			'lottery_wheel_cost'           => 10,
			'lottery_scratch_cost'         => 10,
			'lottery_dice_cost'            => 10,
			'lottery_user_win_limit'       => 0,
			'lottery_allow_repeat'         => 1,
			'lottery_budget_daily_points'  => 20000,
			'lottery_budget_daily_balance' => 300,
			'lottery_limit_user_2s'        => 5,
			'lottery_limit_user_minute'    => 300,
			'lottery_limit_ip_minute'      => 3000,
			'lottery_limit_campaign_second' => 1000,
			'lottery_limit_global_second'  => 2000,
			'lottery_limit_concurrency'    => 500,
		)
	);
	delete_option( 'zse_lottery_schema_error' );

	zse_update_options( array( 'lottery_enabled' => 0 ) );
	$r = lb_draw( $uid, 'wheel', wp_generate_uuid4() );
	lb_add( 'activity_disabled', ! $r['ok'] && 'activity_disabled' === $r['code'], $r );

	zse_update_options( array( 'lottery_enabled' => 1, 'lottery_start_at' => wp_date( 'Y-m-d H:i', time() + 3600, wp_timezone() ) ) );
	$r = lb_draw( $uid, 'wheel', wp_generate_uuid4() );
	lb_add( 'activity_not_started', ! $r['ok'] && 'activity_not_started' === $r['code'], $r );

	zse_update_options( array( 'lottery_start_at' => '', 'lottery_end_at' => wp_date( 'Y-m-d H:i', time() - 3600, wp_timezone() ) ) );
	$r = lb_draw( $uid, 'wheel', wp_generate_uuid4() );
	lb_add( 'activity_ended', ! $r['ok'] && 'activity_ended' === $r['code'], $r );

	zse_update_options( array( 'lottery_end_at' => '' ) );
	update_option( 'zse_lottery_schema_error', current_time( 'mysql' ), false );
	$r = lb_draw( $uid, 'wheel', wp_generate_uuid4() );
	lb_add( 'activity_maintenance', ! $r['ok'] && 'activity_maintenance' === $r['code'], $r );
	delete_option( 'zse_lottery_schema_error' );

	$r = lb_draw( $uid, 'nope', wp_generate_uuid4() );
	lb_add( 'invalid_game', ! $r['ok'] && 'game_disabled' === $r['code'], $r );

	$r = lb_draw( $uid, 'wheel', 'not-a-uuid' );
	lb_add( 'invalid_request_id', ! $r['ok'] && 'invalid_request_id' === $r['code'], $r );

	$wpdb->query( $wpdb->prepare( "DELETE FROM {$tables['daily']} WHERE user_id=%d", $uid ) );
	update_user_meta( $uid, 'points', 100 );
	$r = lb_draw( $uid, 'wheel', wp_generate_uuid4() );
	$free_expected = 100 + ( 'points' === (string) $r['data']['prize_type'] ? (int) $r['data']['prize_value'] : 0 );
	$free_ok = $r['ok'] && 0.0 === (float) $r['data']['cost_amount'] && 'none' === (string) $r['data']['cost_type'] && $free_expected === lb_points( $uid );
	lb_add( 'free_draw', $free_ok, array( 'result' => $r, 'points' => lb_points( $uid ) ) );

	$paid_uuid = wp_generate_uuid4();
	$before    = lb_points( $uid );
	$r = lb_draw( $uid, 'wheel', $paid_uuid );
	$paid_expected = $before - 10 + ( 'points' === (string) $r['data']['prize_type'] ? (int) $r['data']['prize_value'] : 0 );
	$paid_ok = $r['ok'] && 10.0 === (float) $r['data']['cost_amount'] && 'points' === (string) $r['data']['cost_type'] && $paid_expected === lb_points( $uid );
	lb_add( 'paid_draw', $paid_ok, array( 'result' => $r, 'before' => $before, 'after' => lb_points( $uid ) ) );

	$before = lb_points( $uid );
	$r = lb_draw( $uid, 'wheel', $paid_uuid );
	$rows = lb_count( "SELECT COUNT(*) FROM {$tables['requests']} WHERE request_uuid=%s", $paid_uuid );
	lb_add( 'replay_same_uuid', $r['ok'] && $before === lb_points( $uid ) && 1 === $rows, array( 'result' => $r, 'points' => lb_points( $uid ), 'rows' => $rows ) );

	$r = lb_draw( $uid, 'scratch', $paid_uuid );
	lb_add( 'uuid_conflict', ! $r['ok'] && 'request_conflict' === $r['code'], $r );

	update_user_meta( $uid, 'points', 0 );
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$tables['daily']} (user_id,usage_date,game,free_used,paid_used,total_used,updated_at) VALUES (%d,%s,%s,1,0,1,%s) ON DUPLICATE KEY UPDATE free_used=1,total_used=GREATEST(total_used,1),updated_at=VALUES(updated_at)", $uid, current_time( 'Y-m-d' ), 'scratch', current_time( 'mysql' ) ) );
	$r = lb_draw( $uid, 'scratch', wp_generate_uuid4() );
	lb_add( 'insufficient_points', ! $r['ok'] && 'draw_failed' === $r['code'] && 0 === lb_points( $uid ), array( 'result' => $r, 'points' => lb_points( $uid ) ) );

	update_user_meta( $uid, 'points', 100 );
	zse_update_options( array( 'lottery_user_win_limit' => 1 ) );
	$synthetic_uuid = wp_generate_uuid4();
	$wpdb->insert(
		$tables['requests'],
		array(
			'request_uuid'   => $synthetic_uuid,
			'user_id'        => $uid,
			'game'           => 'wheel',
			'prize_type'     => 'points',
			'prize_value'    => 1,
			'award_status'   => 'awarded',
			'request_status' => 'settled',
			'cost_type'      => 'points',
			'cost_amount'    => 10,
			'cost_status'    => 'deducted',
			'created_at'     => current_time( 'mysql' ),
			'updated_at'     => current_time( 'mysql' ),
		)
	);
	$r = lb_draw( $uid, 'wheel', wp_generate_uuid4() );
	lb_add( 'daily_win_limit', ! $r['ok'] && false !== strpos( (string) $r['message'], "\u{4e0a}\u{9650}" ), $r );
	$wpdb->delete( $tables['requests'], array( 'request_uuid' => $synthetic_uuid ) );
	zse_update_options( array( 'lottery_user_win_limit' => 0 ) );

	$snapshot    = ZSE_Lottery_Engine::current_snapshot();
	$campaign_id = is_wp_error( $snapshot ) ? 0 : (int) $snapshot->campaign_id;
	zse_update_options( array( 'lottery_budget_daily_points' => 0 ) );
	$budget_zero = ZSE_Lottery_Engine::reserve_budget( $campaign_id, 'points', 1 );
	zse_update_options( array( 'lottery_budget_daily_points' => 50 ) );
	$reserved = ZSE_Lottery_Engine::reserve_budget( $campaign_id, 'points', 2 );
	$spent    = ZSE_Lottery_Engine::spend_budget( $campaign_id, 'points', 2 );
	lb_add( 'budget_zero_reject', false === $budget_zero && true === $reserved && true === $spent, array( 'zero' => $budget_zero, 'reserved' => $reserved, 'spent' => $spent, 'campaign' => $campaign_id ) );

	$wpdb->query( $wpdb->prepare( "DELETE FROM {$tables['daily']} WHERE user_id=%d", $uid ) );
	update_user_meta( $uid, 'points', 100 );
	$r = lb_draw( $uid, 'dice', wp_generate_uuid4() );
	lb_add( 'dice_draw', $r['ok'] && null !== $r['data']['board_position'], array( 'result' => $r, 'points' => lb_points( $uid ) ) );

	zse_update_options( array( 'lottery_limit_user_2s' => 1 ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$tables['daily']} WHERE user_id=%d", $uid ) );
	usleep( 2100000 );
	$first  = lb_draw( $uid, 'wheel', wp_generate_uuid4() );
	$second = lb_draw( $uid, 'wheel', wp_generate_uuid4() );
	$rate_ok = $first['ok'] && ! $second['ok'] && in_array( (string) $second['code'], array( 'lottery_user_2s', 'admission_rate_limited' ), true );
	lb_add( 'rate_limit_2s', $rate_ok, array( 'first' => $first, 'second' => $second ) );
	zse_update_options( array( 'lottery_limit_user_2s' => 5 ) );

	$wpdb->query( "UPDATE {$tables['inventory_buckets']} SET stock_remaining=0" );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$tables['daily']} WHERE user_id=%d", $uid ) );
	$r = lb_draw( $uid, 'wheel', wp_generate_uuid4() );
	lb_add( 'inventory_zero', ! $r['ok'], $r );

	$env = array(
		'php'      => PHP_VERSION,
		'plugin'   => defined( 'ZSE_VERSION' ) ? ZSE_VERSION : 'n/a',
		'schema'   => get_option( 'zse_lottery_db_version' ),
		'salt_tag' => substr( hash( 'sha256', wp_salt( 'nonce' ) ), 0, 12 ),
		'time'     => current_time( 'mysql' ),
		'timezone' => wp_timezone_string(),
		'user_id'  => $uid,
	);
} finally {
	zse_replace_options( json_decode( (string) file_get_contents( $GLOBALS['lb_opt_file'] ), true ) );
	foreach ( (array) json_decode( (string) file_get_contents( $GLOBALS['lb_bucket_file'] ), true ) as $row ) {
		$wpdb->update(
			$tables['inventory_buckets'],
			array( 'stock_remaining' => (int) $row['stock_remaining'], 'stock_total' => (int) $row['stock_total'] ),
			array( 'id' => (int) $row['id'] ),
			array( '%d', '%d' ),
			array( '%d' )
		);
	}
	delete_option( 'zse_lottery_schema_error' );
	$wpdb->query( "DELETE FROM {$tables['budget_counters']}" );
	foreach ( (array) $budget_backup as $row ) {
		$wpdb->insert( $tables['budget_counters'], $row );
	}
}

$passed = count( array_filter( $GLOBALS['lb_results'], static fn( $r ) => $r['pass'] ) );
$total  = count( $GLOBALS['lb_results'] );
echo wp_json_encode( array( 'env' => $env ?? array(), 'passed' => $passed, 'total' => $total, 'results' => $GLOBALS['lb_results'] ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
echo PHP_EOL;
exit( $passed === $total ? 0 : 1 );
