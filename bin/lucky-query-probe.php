<?php
/**
 * Plugin Name: Sakura lottery query probe (dev only)
 * Description: Per-request SQL profile for /lucky. Copy to wp-content/mu-plugins/ and request a page with ?sakura-prof=<token>; it writes a JSON report to /tmp/lucky-prof/.
 *
 * Why this exists
 * ---------------
 * Query Monitor shows duplicate queries in the browser, but re-measuring after a
 * change means reading a panel by eye. This probe writes the same information as
 * a file so a before/after comparison can be repeated: every statement, grouped
 * by exact text (the way Query Monitor groups duplicates), with the PHP call site
 * that issued it.
 *
 * Usage
 * -----
 *   cp bin/lucky-query-probe.php /path/to/wp-content/mu-plugins/zz-lucky-probe.php
 *   chown www:www /path/to/wp-content/mu-plugins/zz-lucky-probe.php
 *   chmod 644 /path/to/wp-content/mu-plugins/zz-lucky-probe.php
 *   mkdir -p /tmp/lucky-prof && chown www:www /tmp/lucky-prof && chmod 777 /tmp/lucky-prof
 *
 *   # 2 requests: the first one warms the object cache (options, board data).
 *   curl -s -b cookies.txt 'https://example.com/lucky/?sakura-prof=a' >/dev/null
 *   curl -s -b cookies.txt 'https://example.com/lucky/?sakura-prof=a' >/dev/null
 *
 *   # read the report
 *   jq '{queries, duplicate: [.duplicate[] | {count, sql: .sql[:120]}]}' /tmp/lucky-prof/a-report-*.json | tail -40
 *
 * A REST request writes its own report; pass nlucky=<name> to label it:
 *   curl -X POST 'https://example.com/wp-json/sakura-tools/v1/lottery/draw?sakura-prof=d&nlucky=draw' ...
 *
 * Remove the mu-plugin and /tmp/lucky-prof when done. Never ship this: it loads
 * on every request that carries the token and writes to /tmp.
 *
 * @package Sakura\ImageOptimizer
 */

if ( ! isset( $_GET['sakura-prof'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Local profiling switch, no data written back.
	return;
}

$GLOBALS['sakura_prof_token'] = preg_replace( '/[^a-z0-9_-]/i', '', (string) $_GET['sakura-prof'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$GLOBALS['sakura_prof_t0']    = microtime( true );
$GLOBALS['sakura_prof_rows']  = array();

// Hook the query filter instead of reading $wpdb->queries: Query Monitor empties
// that array during dispatch, which makes a shutdown-time reader see nothing.
add_filter(
	'query',
	static function ( $sql ) {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 14 );
		$keep   = array();

		foreach ( $frames as $frame ) {
			$file = isset( $frame['file'] ) ? (string) $frame['file'] : '';
			if ( '' === $file ) {
				continue;
			}
			$file = str_replace(
				array( '/wp-content/plugins/', '/wp-content/', ABSPATH ),
				array( 'plugin/', 'wp-content/', 'abspath/' ),
				$file
			);
			if ( 0 === strpos( $file, 'abspath/wp-includes/' ) ) {
				continue;
			}
			$keep[] = $file . ':' . ( $frame['line'] ?? 0 ) . ' ' . ( $frame['function'] ?? '' );
			if ( count( $keep ) >= 5 ) {
				break;
			}
		}

		$GLOBALS['sakura_prof_rows'][] = array( $sql, implode( ' < ', $keep ) );

		return $sql;
	},
	1
);

add_action(
	'shutdown',
	static function () {
		$rows   = $GLOBALS['sakura_prof_rows'];
		$shapes = array();

		foreach ( $rows as $row ) {
			$sql = preg_replace( '/\s+/', ' ', trim( (string) $row[0] ) );
			// Query Monitor calls two statements duplicates when the text matches,
			// parameters included, so only whitespace is normalised here.
			$shape = substr( $sql, 0, 900 );

			if ( ! isset( $shapes[ $shape ] ) ) {
				$shapes[ $shape ] = array(
					'count'   => 0,
					'sample'  => $sql,
					'callers' => array(),
				);
			}
			++$shapes[ $shape ]['count'];
			$caller = (string) $row[1];
			if ( '' !== $caller ) {
				$shapes[ $shape ]['callers'][ $caller ] = ( $shapes[ $shape ]['callers'][ $caller ] ?? 0 ) + 1;
			}
		}

		$duplicates = array();
		foreach ( $shapes as $info ) {
			if ( $info['count'] > 1 ) {
				$duplicates[] = array(
					'sql'     => $info['sample'],
					'count'   => $info['count'],
					'callers' => array_keys( $info['callers'] ),
				);
			}
		}
		usort( $duplicates, static fn( $a, $b ) => $b['count'] <=> $a['count'] );

		$report = array(
			'uri'          => ( $_SERVER['REQUEST_URI'] ?? '' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Security.NonceVerification.Recommended
			'queries'      => count( $rows ),
			'wall'         => round( microtime( true ) - $GLOBALS['sakura_prof_t0'], 5 ),
			'peak_mem'     => memory_get_peak_usage( true ),
			'duplicate'    => $duplicates,
			'dupe_queries' => array_sum( array_column( $duplicates, 'count' ) ),
			'all'          => array_map(
				static fn( $row ) => array(
					'sql'    => substr( preg_replace( '/\s+/', ' ', (string) $row[0] ), 0, 400 ),
					'caller' => $row[1],
				),
				$rows
			),
		);

		$dir = '/tmp/lucky-prof';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}

		$name = isset( $_GET['nlucky'] ) ? 'rest-' . preg_replace( '/[^a-z0-9_-]/i', '-', (string) $_GET['nlucky'] ) : 'report'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$file = $dir . '/' . $GLOBALS['sakura_prof_token'] . '-' . $name . '-' . gmdate( 'His' ) . '.json';

		file_put_contents( $file, json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	},
	PHP_INT_MAX
);
