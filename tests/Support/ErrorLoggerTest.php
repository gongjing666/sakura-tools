<?php
/**
 * Structured exception log tests.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Support\Error_Logger;

require_once dirname( __DIR__, 2 ) . '/src/Support/Error_Logger.php';

final class ErrorLoggerTest extends TestCase {

	public function test_exception_log_is_searchable_and_keeps_safe_context_and_trace(): void {
		$file = tempnam( sys_get_temp_dir(), 'sakura-error-log-' );
		self::assertIsString( $file );

		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $file );
		$GLOBALS['sakura_test_actions'] = array();

		try {
			$reference = Error_Logger::exception(
				'system-settings/rest/save',
				new \RuntimeException( 'layout write failed' ),
				array(
					'route' => 'sakura-tools/v1/system/layout',
					'user'  => 1,
				)
			);
		} finally {
			ini_set( 'error_log', $previous );
		}

		$log = (string) file_get_contents( $file );
		$actions = (array) $GLOBALS['sakura_test_actions'];

		self::assertMatchesRegularExpression( '/^sakura-[a-f0-9]{12}$/', $reference );
		self::assertStringContainsString( '[sakura-tools][reference=' . $reference . '][severity=error][system-settings/rest/save]', $log );
		self::assertStringContainsString( 'RuntimeException: layout write failed', $log );
		self::assertStringContainsString( 'context={"route":"sakura-tools\/v1\/system\/layout","user":1}', $log );
		self::assertStringContainsString( __FILE__, $log );
		self::assertStringContainsString( 'ErrorLoggerTest', $log );
		self::assertSame( 'sakura_tools_error_log', $actions[0][0] );
		self::assertSame( $reference, $actions[0][1][1] );
		self::assertSame( 'error', $actions[0][1][5] );

		unlink( $file );
	}

	public function test_message_is_single_line_bounded_and_invalid_context_is_reported(): void {
		$file = tempnam( sys_get_temp_dir(), 'sakura-error-log-' );
		self::assertIsString( $file );

		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $file );

		try {
			$reference = Error_Logger::exception(
				'system-settings/probe/test',
				new \RuntimeException( "first line\r\n[sakura-tools] forged line\n" . str_repeat( 'x', 3000 ) ),
				array( 'invalid_utf8' => "\xB1\x31" )
			);
		} finally {
			ini_set( 'error_log', $previous );
		}

		$log = (string) file_get_contents( $file );

		self::assertStringContainsString( '[reference=' . $reference . '][severity=error][system-settings/probe/test]', $log );
		self::assertStringNotContainsString( "\r", $log );
		self::assertStringNotContainsString( "\n[sakura-tools] forged line", $log );
		self::assertStringContainsString( 'context_encode_error=', $log );
		self::assertStringContainsString( 'context_keys=invalid_utf8', $log );
		self::assertLessThan( 5000, strlen( $log ) );

		unlink( $file );
	}

	public function test_a_throwing_log_listener_cannot_replace_the_original_failure(): void {
		$file = tempnam( sys_get_temp_dir(), 'sakura-error-log-' );
		self::assertIsString( $file );

		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $file );
		$GLOBALS['sakura_test_do_action_callback'] = static function (): void {
			throw new \RuntimeException( 'listener failed' );
		};

		try {
			$reference = Error_Logger::exception(
				'system-settings/listener-test',
				new \RuntimeException( 'original failure' )
			);
		} finally {
			ini_set( 'error_log', $previous );
			unset( $GLOBALS['sakura_test_do_action_callback'] );
		}

		$log = (string) file_get_contents( $file );

		self::assertMatchesRegularExpression( '/^sakura-[a-f0-9]{12}$/', $reference );
		self::assertStringContainsString( '[severity=error][system-settings/listener-test] RuntimeException: original failure', $log );
		self::assertStringContainsString( '[reference=' . $reference . '][severity=error][logger-hook] RuntimeException: listener failed', $log );

		unlink( $file );
	}

	public function test_recovered_failure_is_a_warning_and_keeps_the_original_throwable(): void {
		$file = tempnam( sys_get_temp_dir(), 'sakura-error-log-' );
		self::assertIsString( $file );

		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $file );
		$GLOBALS['sakura_test_actions'] = array();

		try {
			$reference = Error_Logger::recovered(
				'user-files/repository/folder-transaction',
				new \RuntimeException( 'deadlock recovered' ),
				array(
					'owner_id' => 7,
					'attempt'  => 3,
				)
			);
		} finally {
			ini_set( 'error_log', $previous );
		}

		$log     = (string) file_get_contents( $file );
		$actions = (array) $GLOBALS['sakura_test_actions'];

		self::assertStringContainsString( '[reference=' . $reference . '][severity=warning][user-files/repository/folder-transaction]', $log );
		self::assertStringContainsString( 'RuntimeException: deadlock recovered', $log );
		self::assertStringContainsString( 'context={"owner_id":7,"attempt":3}', $log );
		self::assertSame( 'warning', $actions[0][1][5] );

		unlink( $file );
	}
}
