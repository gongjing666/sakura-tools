<?php
/**
 * Outermost boundary guards and their one-record behaviour.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Support\Boundary;
use WP_Error;

require_once dirname( __DIR__, 2 ) . '/src/Support/Error_Logger.php';
require_once dirname( __DIR__, 2 ) . '/src/Support/Boundary.php';

final class BoundaryTest extends TestCase {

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
	 * Prepare the per-test log and globals.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->log_file = (string) tempnam( sys_get_temp_dir(), 'sakura-boundary-' );
		$this->previous_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $this->log_file );

		$GLOBALS['sakura_test_actions']       = array();
		$GLOBALS['sakura_test_json']          = array();
		$GLOBALS['sakura_test_wp_die']        = array();
		$GLOBALS['sakura_test_wp_cli_errors'] = array();
		$GLOBALS['sakura_test_current_action'] = '';
		$_POST                               = array();
		$_COOKIE                             = array();
	}

	/**
	 * Restore the log and superglobals.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		ini_set( 'error_log', $this->previous_log );

		if ( '' !== $this->log_file && is_file( $this->log_file ) ) {
			unlink( $this->log_file );
		}

		$_POST   = array();
		$_COOKIE = array();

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
	 * Count #[sakura-tools] records.
	 *
	 * @return int
	 */
	private function records(): int {
		return substr_count( $this->log(), '[sakura-tools][reference=' );
	}

	/**
	 * A REST callback exception becomes one record and a reference-only 500.
	 *
	 * @return void
	 */
	public function test_rest_callback_logs_once_and_returns_reference_only(): void {
		$GLOBALS['sakura_test_current_action'] = 'rest_api_init';
		$_POST['nonce'] = 'nonce-secret-value';
		$_COOKIE['auth'] = 'cookie-secret-value';

		$request = new class() {
			/**
			 * Matched route.
			 *
			 * @return string
			 */
			public function get_route(): string {
				return '/sakura-tools/v1/storage/sync/scan';
			}

			/**
			 * HTTP method.
			 *
			 * @return string
			 */
			public function get_method(): string {
				return 'POST';
			}
		};

		$wrapped = Boundary::rest(
			's3/rest/sync-scan',
			static function () {
				throw new \RuntimeException( 'boom-secret-value' );
			}
		);

		$result = $wrapped( $request );

		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 'sakura_s3_sync_scan_failed', $result->get_error_code() );

		$data = $result->get_error_data();

		self::assertIsArray( $data );
		self::assertSame( 500, $data['status'] );
		self::assertMatchesRegularExpression( '/^sakura-[a-f0-9]{12}$/', $data['reference'] );
		self::assertStringContainsString( '错误编号：' . $data['reference'], $result->get_error_message() );
		self::assertStringNotContainsString( 'boom-secret-value', $result->get_error_message() );
		self::assertStringNotContainsString( 'nonce-secret-value', $result->get_error_message() );
		self::assertStringNotContainsString( 'cookie-secret-value', $result->get_error_message() );
		self::assertSame( 1, $this->records() );
		self::assertStringContainsString( '[severity=error][s3/rest/sync-scan]', $this->log() );
		self::assertStringContainsString( 'sakura-tools/v1/storage/sync/scan', str_replace( '\\/', '/', $this->log() ) );
		self::assertStringContainsString( '"method":"POST"', $this->log() );
		self::assertStringNotContainsString( 'nonce-secret-value', $this->log() );
		self::assertStringNotContainsString( 'cookie-secret-value', $this->log() );
	}

	/**
	 * A business WP_Error is a stable result and must not be logged.
	 *
	 * @return void
	 */
	public function test_rest_business_failure_is_not_logged(): void {
		$business = new WP_Error( 'sakura_business_refusal', '业务不允许', array( 'status' => 403 ) );
		$wrapped  = Boundary::rest(
			's3/rest/sync-scan',
			static function () use ( $business ) {
				return $business;
			}
		);

		self::assertSame( $business, $wrapped( new \stdClass() ) );
		self::assertSame( 0, $this->records() );
	}

	/**
	 * A permission callback failure is recorded with the permission phase.
	 *
	 * @return void
	 */
	public function test_rest_permission_failure_is_logged_and_returns_reference(): void {
		$wrapped  = Boundary::rest_permission(
			'image/rest/backup-probe',
			static function () {
				throw new \RuntimeException( 'capability lookup broke' );
			}
		);
		$result   = $wrapped( new \stdClass() );

		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 'sakura_image_backup_probe_permission_failed', $result->get_error_code() );
		$expected = $result->get_error_data();
		self::assertIsArray( $expected );
		self::assertSame( 500, $expected['status'] );
		self::assertSame( 1, $this->records() );
		self::assertStringContainsString( '[severity=error][image/rest/backup-probe]', $this->log() );
		self::assertStringContainsString( '"phase":"permission"', $this->log() );
		self::assertStringContainsString( '权限检查失败', $result->get_error_message() );
		self::assertStringNotContainsString( 'capability lookup broke', $result->get_error_message() );
	}

	/**
	 * Route registration failures are recorded without breaking other routes.
	 *
	 * @return void
	 */
	public function test_rest_registration_failure_is_recorded_and_swallowed(): void {
		$wrapped = Boundary::rest_registration(
			'image/rest/register-routes',
			static function () {
				throw new \RuntimeException( 'route registration broke' );
			}
		);

		self::assertNull( $wrapped() );
		self::assertSame( 1, $this->records() );
		self::assertStringContainsString( '[severity=error][image/rest/register-routes]', $this->log() );
		self::assertStringContainsString( '"hook":"rest_api_init"', $this->log() );
	}

	/**
	 * AJAX failures return a reference envelope with a 500 status.
	 *
	 * @return void
	 */
	public function test_ajax_failure_returns_reference_envelope(): void {
		$GLOBALS['sakura_test_current_action'] = 'wp_ajax_sakura_probe_backup';
		$wrapped = Boundary::ajax(
			'image/ajax/probe-backup',
			static function () {
				throw new \RuntimeException( 'probe boom' );
			}
		);

		self::assertNull( $wrapped() );
		self::assertNotEmpty( $GLOBALS['sakura_test_json'] );
		$payload = end( $GLOBALS['sakura_test_json'] );

		self::assertFalse( $payload['success'] );
		self::assertSame( 500, $payload['status'] );
		self::assertIsArray( $payload['data'] );
		self::assertStringContainsString( '错误编号：' . $payload['data']['reference'], $payload['data']['message'] );
		self::assertStringNotContainsString( 'probe boom', $payload['data']['message'] );
		self::assertSame( 1, $this->records() );
		self::assertStringContainsString( '[severity=error][image/ajax/probe-backup]', $this->log() );
		self::assertStringContainsString( '"action":"wp_ajax_sakura_probe_backup"', $this->log() );
	}

	/**
	 * admin-post failures render a 500 page with a reference.
	 *
	 * @return void
	 */
	public function test_admin_post_failure_aborts_with_reference_page(): void {
		$wrapped = Boundary::admin_post(
			's3/admin/post-alerts-save',
			static function () {
				throw new \RuntimeException( 'alerts boom' );
			}
		);

		try {
			$wrapped();
			self::fail( 'Expected wp_die to abort the request.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'wp_die:', $error->getMessage() );
		}

		self::assertNotEmpty( $GLOBALS['sakura_test_wp_die'] );
		$die = $GLOBALS['sakura_test_wp_die'][0];

		self::assertStringContainsString( '错误编号：', $die['message'] );
		self::assertStringNotContainsString( 'alerts boom', $die['message'] );
		self::assertSame( array( 'response' => 500 ), $die['args'] );
		self::assertSame( 1, $this->records() );
		self::assertStringContainsString( '[severity=error][s3/admin/post-alerts-save]', $this->log() );
	}

	/**
	 * A renderer failure is caught by the shared admin boundary.
	 *
	 * @return void
	 */
	public function test_renderer_failure_aborts_with_reference_page(): void {
		try {
			Boundary::admin(
				'image/admin/render',
				static function (): void {
					throw new \RuntimeException( 'renderer boom' );
				},
				array(
					'module' => 'image',
					'tab'    => 'rules',
				)
			);
			self::fail( 'Expected wp_die to abort the page.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'wp_die:', $error->getMessage() );
		}

		$die = $GLOBALS['sakura_test_wp_die'][0];

		self::assertSame( array( 'response' => 500 ), $die['args'] );
		self::assertStringContainsString( '错误编号：', $die['message'] );
		self::assertSame( 1, $this->records() );
		self::assertStringContainsString( '[severity=error][image/admin/render]', $this->log() );
		self::assertStringContainsString( '"module":"image","tab":"rules"', $this->log() );
	}

	/**
	 * Cron failures are recorded and do not abort the scheduled run.
	 *
	 * @return void
	 */
	public function test_cron_failure_is_recorded_and_swallowed(): void {
		$GLOBALS['sakura_test_current_action'] = 'sakura_imgopt_s3_delete_tick';
		$wrapped = Boundary::cron(
			's3/cron/delete-tick',
			static function () {
				throw new \RuntimeException( 'cron boom' );
			}
		);

		self::assertNull( $wrapped() );
		self::assertSame( 1, $this->records() );
		self::assertStringContainsString( '[severity=error][s3/cron/delete-tick]', $this->log() );
		self::assertStringContainsString( '"hook":"sakura_imgopt_s3_delete_tick"', $this->log() );
	}

	/**
	 * A background worker records its own failure and returns the fallback.
	 *
	 * @return void
	 */
	public function test_worker_failure_is_recorded_outside_a_request_boundary(): void {
		$result = Boundary::worker(
			's3/worker/delete-tick',
			static function (): int {
				throw new \RuntimeException( 'worker boom' );
			},
			0
		);

		self::assertSame( 0, $result );
		self::assertSame( 1, $this->records() );
		self::assertStringContainsString( '[severity=error][s3/worker/delete-tick]', $this->log() );
	}

	/**
	 * A worker inside a REST request lets the REST boundary record once.
	 *
	 * @return void
	 */
	public function test_worker_inside_rest_boundary_is_logged_once_by_rest(): void {
		$rest   = Boundary::rest(
			's3/rest/sync-scan',
			static function () {
				return Boundary::worker(
					's3/worker/delete-tick',
					static function (): int {
						throw new \RuntimeException( 'worker inside rest' );
					},
					0
				);
			}
		);
		$result = $rest( new \stdClass() );

		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 1, $this->records() );
		self::assertStringContainsString( '[severity=error][s3/rest/sync-scan]', $this->log() );
		self::assertStringNotContainsString( '[s3/worker/delete-tick]', $this->log() );
	}

	/**
	 * A worker inside cron records itself; the cron fallback stays quiet.
	 *
	 * @return void
	 */
	public function test_worker_inside_cron_records_its_own_context_once(): void {
		$GLOBALS['sakura_test_current_action'] = 'sakura_imgopt_s3_delete_tick';
		$cron = Boundary::cron(
			's3/cron/delete-tick',
			static function () {
				return Boundary::worker(
					's3/worker/delete-tick',
					static function (): int {
						throw new \RuntimeException( 'worker inside cron' );
					},
					0
				);
			}
		);

		self::assertSame( 0, $cron() );
		self::assertSame( 1, $this->records() );
		self::assertStringContainsString( '[severity=error][s3/worker/delete-tick]', $this->log() );
		self::assertStringNotContainsString( '[s3/cron/delete-tick]', $this->log() );
	}

	/**
	 * CLI failures log once and report a reference through WP_CLI::error().
	 *
	 * @return void
	 */
	public function test_cli_failure_is_recorded_and_reported_with_reference(): void {
		try {
			Boundary::cli(
				's3/cli/upload',
				static function (): void {
					throw new \RuntimeException( 'cli boom' );
				}
			);
			self::fail( 'Expected WP_CLI::error to abort the command.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'WP_CLI::error:', $error->getMessage() );
		}

		self::assertNotEmpty( $GLOBALS['sakura_test_wp_cli_errors'] );
		$cli_error = $GLOBALS['sakura_test_wp_cli_errors'][0];

		self::assertStringContainsString( '命令执行失败', $cli_error['message'] );
		self::assertStringContainsString( '错误编号：', $cli_error['message'] );
		self::assertStringNotContainsString( 'cli boom', $cli_error['message'] );
		self::assertSame( 1, $this->records() );
		self::assertStringContainsString( '[severity=error][s3/cli/upload]', $this->log() );
	}

	/**
	 * A front-end endpoint records and delegates the reference to its responder.
	 *
	 * @return void
	 */
	public function test_frontend_failure_passes_reference_to_responder(): void {
		$captured = '';
		$wrapped  = Boundary::frontend(
			's3/frontend/metrics',
			static function () {
				throw new \RuntimeException( 'metrics boom' );
			},
			static function ( string $reference ) use ( &$captured ): void {
				$captured = $reference;
			}
		);

		self::assertNull( $wrapped() );
		self::assertMatchesRegularExpression( '/^sakura-[a-f0-9]{12}$/', $captured );
		self::assertSame( 1, $this->records() );
		self::assertStringContainsString( '[severity=error][s3/frontend/metrics]', $this->log() );
	}
}
