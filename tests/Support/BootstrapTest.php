<?php
/**
 * Bootstrap JSON encoder tests.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Support\Bootstrap;

require_once dirname( __DIR__, 2 ) . '/src/Support/Error_Logger.php';
require_once dirname( __DIR__, 2 ) . '/src/Support/Bootstrap.php';

final class BootstrapTest extends TestCase {

	/**
	 * Temporary error log path.
	 *
	 * @var string
	 */
	private string $log_file = '';

	/**
	 * Previous error_log ini value.
	 *
	 * @var string
	 */
	private string $previous_log = '';

	/**
	 * Prepare log globals.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->log_file = (string) tempnam( sys_get_temp_dir(), 'sakura-bootstrap-' );
		$this->previous_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $this->log_file );

		$GLOBALS['sakura_test_actions'] = array();
		$GLOBALS['sakura_test_wp_die']  = array();
	}

	/**
	 * Restore the log.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		ini_set( 'error_log', $this->previous_log );

		if ( '' !== $this->log_file && is_file( $this->log_file ) ) {
			unlink( $this->log_file );
		}

		parent::tearDown();
	}

	/**
	 * Read the captured log.
	 *
	 * @return string
	 */
	private function log(): string {
		return is_file( $this->log_file ) ? (string) file_get_contents( $this->log_file ) : '';
	}

	/**
	 * Valid data encodes with the same flags as the page bootstrap contract.
	 *
	 * @return void
	 */
	public function test_valid_payload_encodes_without_logging(): void {
		$payload = array(
			'page' => array( 'id' => 'image-rules' ),
			'text' => '樱花',
		);

		$encoded = Bootstrap::encode( $payload, 'sakura-image-bootstrap' );

		self::assertSame(
			wp_json_encode( $payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			$encoded
		);
		self::assertSame( '', $this->log() );
	}

	/**
	 * An unencodable payload records one reference and stops the page.
	 *
	 * @return void
	 */
	public function test_invalid_payload_logs_and_stops_the_page(): void {
		$payload = array(
			'page' => array( 'id' => 'image-rules' ),
			'bad'  => "\xB1\x31",
		);

		try {
			Bootstrap::encode( $payload, 'sakura-image-bootstrap' );
			self::fail( 'Expected wp_die to stop the page.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'wp_die:', $error->getMessage() );
		}

		self::assertNotEmpty( $GLOBALS['sakura_test_wp_die'] );
		$die = $GLOBALS['sakura_test_wp_die'][0];

		self::assertSame( array( 'response' => 500 ), $die['args'] );
		self::assertStringContainsString( '错误编号：', $die['message'] );
		self::assertStringContainsString( '[severity=error][image/admin/bootstrap-encode]', $this->log() );
		self::assertStringContainsString( '"page":"image-rules"', $this->log() );
		self::assertStringContainsString( '"script":"sakura-image-bootstrap"', $this->log() );
		self::assertStringContainsString( '"keys":["page","bad"]', $this->log() );
		self::assertSame( 1, substr_count( $this->log(), '[sakura-tools][reference=' ) );
	}

	/**
	 * Front-end callers can pass their explicit context and flags.
	 *
	 * @return void
	 */
	public function test_explicit_context_and_flags_are_honoured(): void {
		$payload = array(
			'a' => 'x',
			'b' => "\xB1\x31",
		);

		try {
			Bootstrap::encode(
				$payload,
				'sakura-lottery-bootstrap',
				'lottery-center',
				'lottery/frontend/bootstrap-encode',
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
			);
			self::fail( 'Expected wp_die to stop the page.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'wp_die:', $error->getMessage() );
		}

		self::assertStringContainsString( '[severity=error][lottery/frontend/bootstrap-encode]', $this->log() );
		self::assertStringContainsString( '"page":"lottery-center"', $this->log() );
	}
}
