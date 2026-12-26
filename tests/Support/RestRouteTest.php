<?php
/**
 * REST route helper: derived contexts and guarded callbacks.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Support\Rest_Route;
use WP_Error;

require_once dirname( __DIR__, 2 ) . '/src/Support/Error_Logger.php';
require_once dirname( __DIR__, 2 ) . '/src/Support/Boundary.php';
require_once dirname( __DIR__, 2 ) . '/src/Support/Rest_Route.php';

final class RestRouteTest extends TestCase {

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
	 * Prepare the route and log globals.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->log_file = (string) tempnam( sys_get_temp_dir(), 'sakura-rest-route-' );
		$this->previous_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $this->log_file );

		$GLOBALS['sakura_test_rest_routes'] = array();
		$GLOBALS['sakura_test_actions']     = array();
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
	 * Route patterns map to stable three-segment contexts.
	 *
	 * @return void
	 */
	public function test_context_is_derived_from_namespace_and_route(): void {
		$cases = array(
			array( 'sakura-tools/v1', '/system', 'system-settings/rest/system' ),
			array( 'sakura-tools/v1', '/system/layout', 'system-settings/rest/layout' ),
			array( 'sakura-tools/v1', '/pages/(?P<page>[a-z0-9-]+)', 'admin-page/rest/pages' ),
			array( 'sakura-tools/v1', '/image/rules', 'image/rest/rules' ),
			array( 'sakura-tools/v1', '/image/backup/cards/access', 'image/rest/backup-cards-access' ),
			array( 'sakura-tools/v1', '/storage', 's3/rest/storage' ),
			array( 'sakura-tools/v1', '/storage/sync/scan', 's3/rest/sync-scan' ),
			array( 'sakura-tools/v1', '/storage/queue/(?P<action>retry|drop)', 's3/rest/queue' ),
			array( 'sakura-tools/v1', '/media/folders', 'user-files/rest/media-folders' ),
			array( 'sakura-tools/v1', '/zibll/performance/warm', 'zibll/rest/performance-warm' ),
			array( 'sakura-tools/v1', '/zibll/lottery/pools/(?P<game>[a-z]+)/draft', 'lottery/rest/admin-pools-draft' ),
			array( 'sakura-tools/v1', '/zibll/lottery/records', 'lottery/rest/admin-records' ),
			array( 'sakura-tools/v1', '/lottery/draw', 'lottery/rest/draw' ),
			array( 'sakura-tools/v1', '/lottery/records', 'lottery/rest/records' ),
			array( 'sufm/v1', '/summary', 'user-files/rest/summary' ),
			array( 'sufm/v1', '/uploads', 'user-files/rest/uploads' ),
			array( 'sufm/v1', '/admin/delete-requests/(?P<id>\d+)/review', 'user-files/rest/admin-delete-requests-review' ),
			array( 'sufm/v1', '/space/orders/(?P<num>[A-Za-z0-9]+)/status', 'user-files/rest/space-orders-status' ),
			array( 'sufm/v1', '/admin/users/(?P<id>\d+)/quota', 'user-files/rest/admin-users-quota' ),
			array( 'sufm/v1', '/picker/item', 'user-files/rest/picker-item' ),
		);

		foreach ( $cases as $case ) {
			self::assertSame(
				$case[2],
				Rest_Route::context( $case[0], $case[1] ),
				$case[0] . ' ' . $case[1]
			);
		}
	}

	/**
	 * Registering a route wraps both callbacks and records one failure.
	 *
	 * @return void
	 */
	public function test_register_guards_callback_and_permission(): void {
		Rest_Route::register(
			'sakura-tools/v1',
			'/storage/sync/scan',
			array(
				'methods'             => 'POST',
				'callback'            => static function () {
					throw new \RuntimeException( 'route callback boom' );
				},
				'permission_callback' => static function () {
					throw new \RuntimeException( 'route permission boom' );
				},
			)
		);

		$routes = $GLOBALS['sakura_test_rest_routes'];
		self::assertArrayHasKey( 'sakura-tools/v1/storage/sync/scan', $routes );

		$route = $routes['sakura-tools/v1/storage/sync/scan'];
		self::assertSame( 'POST', $route['methods'] );
		self::assertIsCallable( $route['callback'] );
		self::assertIsCallable( $route['permission_callback'] );

		$callback = $route['callback']( new \stdClass() );
		self::assertInstanceOf( WP_Error::class, $callback );
		self::assertSame( 500, $callback->get_error_data()['status'] ?? null );

		$permission = $route['permission_callback']( new \stdClass() );
		self::assertInstanceOf( WP_Error::class, $permission );
		self::assertSame( 500, $permission->get_error_data()['status'] ?? null );

		self::assertSame( 2, substr_count( $this->log(), '[sakura-tools][reference=' ) );
		self::assertStringContainsString( '[severity=error][s3/rest/sync-scan]', $this->log() );
		self::assertStringContainsString( '"phase":"permission"', $this->log() );
	}

	/**
	 * A successful callback result and permission value pass through unchanged.
	 *
	 * @return void
	 */
	public function test_register_preserves_success_values_without_logging(): void {
		Rest_Route::register(
			'sakura-tools/v1',
			'/system/layout',
			array(
				'methods'             => 'POST',
				'callback'            => static function () {
					return array( 'ok' => true );
				},
				'permission_callback' => static function (): bool {
					return true;
				},
			)
		);

		$route = $GLOBALS['sakura_test_rest_routes']['sakura-tools/v1/system/layout'];

		self::assertSame( array( 'ok' => true ), $route['callback']( new \stdClass() ) );
		self::assertTrue( $route['permission_callback']( new \stdClass() ) );
		self::assertSame( '', $this->log() );
	}

	/**
	 * Endpoint lists keep their shape while every callback is guarded.
	 *
	 * @return void
	 */
	public function test_register_accepts_an_endpoint_list(): void {
		Rest_Route::register(
			'sakura-tools/v1',
			'/system/read-write',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static function () {
						return 'read';
					},
					'permission_callback' => static function (): bool {
						return true;
					},
				),
				array(
					'methods'             => 'POST',
					'callback'            => static function () {
						return 'write';
					},
					'permission_callback' => static function (): bool {
						return true;
					},
				),
			)
		);

		$route = $GLOBALS['sakura_test_rest_routes']['sakura-tools/v1/system/read-write'];

		self::assertCount( 2, $route );
		self::assertSame( 'read', $route[0]['callback']( new \stdClass() ) );
		self::assertSame( 'write', $route[1]['callback']( new \stdClass() ) );
		self::assertTrue( $route[0]['permission_callback']( new \stdClass() ) );
		self::assertTrue( $route[1]['permission_callback']( new \stdClass() ) );
	}

	/**
	 * Route options beside an endpoint list pass through unchanged.
	 *
	 * @return void
	 */
	public function test_register_keeps_route_options_beside_endpoint_lists(): void {
		Rest_Route::register(
			'sakura-tools/v1',
			'/system/options',
			array(
				'schema' => static function (): array {
					return array( 'type' => 'object' );
				},
				0        => array(
					'methods'             => 'GET',
					'callback'            => static function () {
						throw new \RuntimeException( 'options endpoint boom' );
					},
					'permission_callback' => static function (): bool {
						return true;
					},
				),
			)
		);

		$route = $GLOBALS['sakura_test_rest_routes']['sakura-tools/v1/system/options'];

		self::assertIsCallable( $route['schema'] );
		self::assertIsCallable( $route[0]['callback'] );
		self::assertInstanceOf( WP_Error::class, $route[0]['callback']( new \stdClass() ) );
	}
}
