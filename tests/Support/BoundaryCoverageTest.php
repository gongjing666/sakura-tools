<?php
/**
 * Source-level guards for the outermost boundary wiring.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;

final class BoundaryCoverageTest extends TestCase {

	/**
	 * Repository root.
	 *
	 * @return string
	 */
	private function root(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * All PHP files below a directory.
	 *
	 * @param string $relative Directory relative to the repository root.
	 * @return array<int, string> Repository-relative paths.
	 */
	private function php_files( string $relative ): array {
		$root     = $this->root();
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root . '/' . trim( $relative, '/' ), \FilesystemIterator::SKIP_DOTS )
		);
		$files    = array();

		foreach ( $iterator as $file ) {
			if ( $file->isFile() && 'php' === $file->getExtension() ) {
				$files[] = str_replace( $root . '/', '', $file->getPathname() );
			}
		}

		sort( $files );

		return $files;
	}

	/**
	 * Plugin source does not register REST routes outside the shared helper.
	 *
	 * @return void
	 */
	public function test_rest_routes_only_go_through_the_rest_route_helper(): void {
		$callers = array();

		foreach ( $this->php_files( 'src' ) as $file ) {
			$source = (string) file_get_contents( $this->root() . '/' . $file );

			if ( preg_match( '/\bregister_rest_route\s*\(/', $source ) ) {
				$callers[] = $file;
			}
		}

		self::assertSame( array( 'src/Support/Rest_Route.php' ), $callers );
	}

	/**
	 * Every AJAX and admin-post hook registration sits inside its boundary.
	 *
	 * @return void
	 */
	public function test_every_ajax_and_admin_post_hook_is_guarded(): void {
		$missing = array();

		foreach ( $this->php_files( 'src' ) as $file ) {
			$lines = file( $this->root() . '/' . $file, FILE_IGNORE_NEW_LINES );

			if ( ! is_array( $lines ) ) {
				continue;
			}

			foreach ( $lines as $number => $line ) {
				if ( ! str_contains( $line, 'add_action(' ) ) {
					continue;
				}

				if ( str_contains( $line, 'wp_ajax_' ) && ! str_contains( $line, 'Boundary::ajax(' ) ) {
					$missing[] = $file . ':' . ( $number + 1 );
				}

				if ( str_contains( $line, 'admin_post_' ) && ! str_contains( $line, 'Boundary::admin_post(' ) ) {
					$missing[] = $file . ':' . ( $number + 1 );
				}
			}
		}

		self::assertSame( array(), $missing );
	}

	/**
	 * Every admin renderer call is dispatched through Boundary::admin().
	 *
	 * @return void
	 */
	public function test_admin_renderer_dispatch_uses_the_shared_boundary(): void {
		$menu = (string) file_get_contents( $this->root() . '/src/Admin/Menu.php' );

		self::assertStringContainsString( 'Boundary::admin(', $menu );
		self::assertStringContainsString( "Registry::log_module( \$module ) . '/admin/render'", $menu );
	}

	/**
	 * Views never echo an unchecked wp_json_encode result.
	 *
	 * @return void
	 */
	public function test_views_do_not_echo_unchecked_json(): void {
		$unchecked = array();

		foreach ( $this->php_files( 'includes/views' ) as $file ) {
			$source = (string) file_get_contents( $this->root() . '/' . $file );

			if ( preg_match( '/echo\s+wp_json_encode\s*\(/', $source ) ) {
				$unchecked[] = $file;
			}
		}

		self::assertSame( array(), $unchecked );
		self::assertStringContainsString( 'false === $bootstrap', (string) file_get_contents( $this->root() . '/includes/views/system-settings.php' ) );
	}

	/**
	 * Legacy two-segment event contexts are not left in the source.
	 *
	 * @return void
	 */
	public function test_no_two_segment_event_contexts_remain(): void {
		$legacy = array(
			'system-settings/rest-read',
			'system-settings/rest-save',
			'system-settings/render',
			'system-settings/probe-',
			'system-settings/bootstrap-encode',
			'admin-page/rest-read',
			'admin-page/manifest-encode',
			'admin-route/gate-',
		);
		$found  = array();

		foreach ( $this->php_files( 'src' ) as $file ) {
			$source = (string) file_get_contents( $this->root() . '/' . $file );

			foreach ( $legacy as $needle ) {
				if ( str_contains( $source, $needle ) ) {
					$found[] = $file . ': ' . $needle;
				}
			}
		}

		self::assertSame( array(), $found );
	}

	/**
	 * Wrapper counts match the inventoried boundary surfaces.
	 *
	 * @return void
	 */
	public function test_boundary_wrapper_counts_match_the_inventoried_surfaces(): void {
		$source = '';

		foreach ( $this->php_files( 'src' ) as $file ) {
			$source .= (string) file_get_contents( $this->root() . '/' . $file );
		}

		$expected = array(
			'Rest_Route::register('             => 79,
			'Boundary::rest_registration('      => 10,
			'Boundary::ajax('                   => 9,
			'Boundary::admin_post('             => 9,
			'Boundary::cli('                    => 31,
			'Boundary::cron('                   => 17,
			'Boundary::worker('                 => 13,
			'Boundary::admin('                  => 1,
		);

		foreach ( $expected as $needle => $count ) {
			self::assertSame( $count, substr_count( $source, $needle ), $needle );
		}
	}
}
