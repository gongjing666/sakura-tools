<?php
/**
 * Environment probe failure isolation.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Admin\Environment_Report;

require_once dirname( __DIR__, 2 ) . '/src/Support/Error_Logger.php';
require_once dirname( __DIR__, 2 ) . '/src/Admin/Environment_Report.php';

final class EnvironmentReportResilienceTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['sakura_test_probe_throw_mimes'], $GLOBALS['sakura_test_actions'] );
	}

	/**
	 * Logged operation contexts, in order.
	 *
	 * @return array<int,string>
	 */
	private function contexts(): array {
		return array_map(
			static fn( array $action ): string => (string) $action[1][2],
			(array) ( $GLOBALS['sakura_test_actions'] ?? array() )
		);
	}

	public function test_image_editor_probe_failure_becomes_a_visible_failed_check(): void {
		$GLOBALS['sakura_test_probe_throw_mimes'] = array( 'image/webp' );
		$GLOBALS['sakura_test_actions']            = array();

		$report = Environment_Report::collect();
		$checks = array_column( (array) $report['checks'], null, 'key' );

		self::assertArrayHasKey( 'probe-editor-image-webp', $checks );
		self::assertSame( 'fail', $checks['probe-editor-image-webp']['state'] );
		self::assertMatchesRegularExpression( '/^检测失败（sakura-[a-f0-9]{12}）$/', $checks['probe-editor-image-webp']['value'] );
		self::assertNotEmpty( $report['probe_errors'] );
		self::assertSame( 'sakura_tools_error_log', $GLOBALS['sakura_test_actions'][0][0] );
		self::assertContains( 'system-settings/probe/editor-image-webp', $this->contexts() );
	}

	public function test_database_probe_failure_does_not_abort_the_report(): void {
		$previous = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new class() {
			public function db_version() {
				throw new \RuntimeException( 'database version probe failed' );
			}
		};
		$GLOBALS['sakura_test_actions'] = array();

		try {
			$report = Environment_Report::collect();
		} finally {
			if ( null === $previous ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $previous;
			}
		}

		$checks = array_column( (array) $report['checks'], null, 'key' );

		self::assertArrayHasKey( 'probe-database', $checks );
		self::assertSame( 'fail', $checks['probe-database']['state'] );
		self::assertSame( '', $report['wordpress']['db_version'] );
		self::assertContains( 'system-settings/probe/database', $this->contexts() );
	}
}
