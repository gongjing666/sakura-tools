<?php
/**
 * React mount for the lottery records tab.
 *
 * @package Sakura\ImageOptimizer
 *
 * @var array<string,mixed> $data Payload.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo '<script type="application/json" id="sakura-lottery-records-bootstrap">';
echo \Sakura\ImageOptimizer\Support\Bootstrap::encode( $data, 'sakura-lottery-records-bootstrap' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encoded with JSON_HEX_TAG.
echo '</script>';

\Sakura\ImageOptimizer\Admin\UI::page(
	$data['page'],
	static function (): void {
		// Empty on purpose: React fills the page body.
	}
);
