<?php
/**
 * Legacy S3 debug / compatibility channel.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\S3;

defined( 'ABSPATH' ) || exit;

/**
 * Emits one line to the legacy `sakura_imgopt_s3_log` hook only while
 * WP_DEBUG is enabled.
 *
 * This is not the plugin's production error logger. Unexpected exceptions and
 * handled failures use `Support\Error_Logger` so every module shares one
 * reference, severity, context and output contract. Keep this class only for
 * existing S3 debug listeners and verbose diagnostics.
 */
final class Log {

	/**
	 * Write one sanitized debug line to the legacy S3 hook.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function write( string $message ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			do_action( 'sakura_imgopt_s3_log', preg_replace( '/[\r\n]+/', ' ', $message ) );
		}
	}
}
