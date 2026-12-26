<?php
/**
 * The cost estimator island mount.
 *
 * @package Sakura_Image_Optimizer
 *
 * @var array<string,mixed> $data App_Manifest::payload( 'storage-cost' ) output.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! current_user_can( 'manage_options' ) ) {
	return;
}

echo '<script type="application/json" id="sakura-cost-bootstrap">';
echo \Sakura\ImageOptimizer\Support\Bootstrap::encode( $data, 'sakura-cost-bootstrap' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encoded with JSON_HEX_TAG.
echo '</script>';

\Sakura\ImageOptimizer\Admin\UI::page(
	$data['page'],
	static function (): void {
		// Empty on purpose: the React tree fills the body once it mounts.
	}
);
