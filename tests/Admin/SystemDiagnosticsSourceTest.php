<?php
/**
 * Static guards for the environment page's browser diagnostics.
 *
 * These assertions deliberately lock the failure paths rather than the happy
 * path: a future refactor must not reintroduce a swallowed JSON parse error,
 * a generic render log without scope, or a save failure that never reaches the
 * browser console.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;

final class SystemDiagnosticsSourceTest extends TestCase {

	/**
	 * Read one source file.
	 *
	 * @param string $relative Repository-relative path.
	 * @return string
	 */
	private function source( string $relative ): string {
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative );

		self::assertIsString( $source, $relative . ' must be readable.' );

		return $source;
	}

	public function test_layout_save_keeps_the_original_failure_and_logs_it(): void {
		$boot = $this->source( 'assets/ui/src/system/boot.js' );
		$app  = $this->source( 'assets/ui/src/system/app.jsx' );

		self::assertStringContainsString( 'readJsonResponse( response, \'system-settings/layout-save\' )', $boot );
		self::assertStringContainsString( 'cause: error', $boot );
		self::assertStringContainsString( "contractError( 'system-settings/layout-response', 'layout.gaps' )", $boot );
		self::assertStringContainsString( 'function integerValue( value, path, field = {} )', $boot );
		self::assertStringContainsString( '! /^-?\\d+$/.test( text )', $boot );
		self::assertStringContainsString( 'Number.isInteger( number )', $boot );
		self::assertStringContainsString( 'number < Number( field.min )', $boot );
		self::assertStringContainsString( 'number > Number( field.max )', $boot );
		self::assertStringNotContainsString( 'response.json().catch', $boot );
		self::assertStringContainsString( "logError( 'system-settings/layout-save', error", $app );
		self::assertStringContainsString( 'error.userMessage', $app );
	}

	public function test_environment_card_names_the_exact_missing_payload_path(): void {
		$components = $this->source( 'assets/ui/src/system/components.jsx' );

		self::assertStringContainsString( "requireGroup( card, 'runtime' )", $components );
		self::assertStringContainsString( "requireGroup( card, 'image' )", $components );
		self::assertStringContainsString( "requireGroup( card, 'checks' )", $components );
		self::assertStringContainsString( "requireGroup( card, 'extensions' )", $components );
		self::assertStringContainsString( 'cards.environment.groups.${ id }', $components );
	}

	public function test_render_and_navigation_failures_keep_their_scope(): void {
		$boundary = $this->source( 'assets/ui/src/shared/error-boundary.jsx' );
		$router   = $this->source( 'assets/ui/src/admin-app/router.js' );
		$shell    = $this->source( 'assets/ui/src/admin-app/index.jsx' );

		self::assertStringContainsString( 'this.props.scope', $boundary );
		self::assertStringContainsString( 'componentStack', $boundary );
		self::assertStringContainsString( "logError( 'navigation/fetch', error", $router );
		self::assertStringContainsString( "logError( 'navigation/apply', error", $router );
		self::assertStringContainsString( "logError( 'navigation/unhandled', error", $router );
		self::assertStringContainsString( 'scope={ `page:${ page }` }', $shell );
		self::assertStringContainsString( "window.addEventListener( 'unhandledrejection'", $shell );
	}

	public function test_php_bootstrap_encoding_failure_is_logged_instead_of_printing_empty_json(): void {
		$view = $this->source( 'includes/views/system-settings.php' );
		$page = $this->source( 'src/Admin/UI/Page.php' );

		self::assertStringContainsString( 'system-settings/admin/bootstrap-encode', $view );
		self::assertStringContainsString( 'false === $bootstrap', $view );
		self::assertStringContainsString( 'admin-page/admin/manifest-encode', $page );
		self::assertStringContainsString( 'false === $manifest', $page );
	}
}
