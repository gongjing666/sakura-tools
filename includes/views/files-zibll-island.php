<?php
/**
 * React mount for the Zibll-only file space tab.
 *
 * @package Sakura\ImageOptimizer
 *
 * @var array<string,mixed> $data Space_Payload::build() output.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo '<script type="application/json" id="sakura-files-zibll-bootstrap">';
echo \Sakura\ImageOptimizer\Support\Bootstrap::encode( $data, 'sakura-files-zibll-bootstrap' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encoded with JSON_HEX_TAG.
echo '</script>';

\Sakura\ImageOptimizer\Admin\UI::page(
	$data['page'],
	static function (): void {
		// Empty on purpose: React fills the page body.
	}
);
