<?php
/**
 * Structured diagnostic logging for every plugin runtime surface.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Writes one searchable diagnostic record and returns its operator reference.
 *
 * The reference is shown to the operator while the exception class, message,
 * source location, request context and stack stay in the PHP error log. That
 * keeps the UI free of implementation details without leaving support with a
 * vague "something failed" line.
 */
final class Error_Logger {

	/**
	 * Maximum exception message and encoded context lengths kept in one line.
	 */
	private const MESSAGE_LIMIT = 2000;
	private const CONTEXT_LIMIT = 4000;

	/**
	 * Log one unexpected exception at the outermost runtime boundary.
	 *
	 * @param string               $context Stable operation id, e.g. `system-settings/rest/save`.
	 * @param \Throwable           $error   Exception or error.
	 * @param array<string, mixed> $details Non-secret diagnostic context.
	 * @return string Searchable reference shown to the operator.
	 */
	public static function exception( string $context, \Throwable $error, array $details = array() ): string {
		return self::write( 'error', $context, $error, $details );
	}

	/**
	 * Log one handled failure that recovered or degraded without aborting.
	 *
	 * The original throwable and stack stay available, but the severity is a
	 * warning so support can distinguish a contained failure from an error that
	 * escaped to the request, command or worker boundary.
	 *
	 * @param string               $context Stable operation id, e.g. `user-files/repository/folder-transaction`.
	 * @param \Throwable           $error   Handled exception or error.
	 * @param array<string, mixed> $details Non-secret diagnostic context.
	 * @return string Searchable reference.
	 */
	public static function recovered( string $context, \Throwable $error, array $details = array() ): string {
		return self::write( 'warning', $context, $error, $details );
	}

	/**
	 * Write one diagnostic record.
	 *
	 * @param string               $severity `error` or `warning`.
	 * @param string               $context  Stable operation id.
	 * @param \Throwable           $error    Exception or error.
	 * @param array<string, mixed> $details  Non-secret diagnostic context.
	 * @return string Searchable reference.
	 */
	private static function write( string $severity, string $context, \Throwable $error, array $details ): string {
		$reference = self::reference();
		$encoded   = wp_json_encode( $details );
		$line      = sprintf(
			'[sakura-tools][reference=%s][severity=%s][%s] %s: %s at %s:%d',
			$reference,
			$severity,
			$context,
			get_class( $error ),
			self::single_line( $error->getMessage(), self::MESSAGE_LIMIT ),
			$error->getFile(),
			$error->getLine()
		);

		if ( is_string( $encoded ) && '{}' !== $encoded ) {
			$line .= ' | context=' . self::single_line( $encoded, self::CONTEXT_LIMIT );
		} elseif ( false === $encoded ) {
			$line .= ' | context_encode_error=' . self::single_line( json_last_error_msg(), 200 )
				. ' context_keys=' . implode( ',', array_keys( $details ) );
		}

		$line .= "\n" . $error->getTraceAsString();

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The plugin owns the record; PHP / WordPress decide its destination.
		error_log( $line );

		try {
			do_action( 'sakura_tools_error_log', $line, $reference, $context, $error, $details, $severity );
		} catch ( \Throwable $hook_error ) {
			/*
			 * A diagnostics listener must never replace the original failure.
			 * Keep the reference and the hook failure in the same log stream,
			 * without calling this logger recursively.
			 */
			$hook_line = sprintf(
				'[sakura-tools][reference=%s][severity=error][logger-hook] %s: %s at %s:%d',
				$reference,
				get_class( $hook_error ),
				self::single_line( $hook_error->getMessage(), self::MESSAGE_LIMIT ),
				$hook_error->getFile(),
				$hook_error->getLine()
			);

			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The original failure is already logged; preserve the listener failure too.
			error_log( $hook_line );
		}

		return $reference;
	}

	/**
	 * Keep one log field on a single, bounded line.
	 *
	 * @param string $value  Raw value.
	 * @param int    $length Maximum length.
	 * @return string
	 */
	private static function single_line( string $value, int $length ): string {
		$value = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value );
		$value = is_string( $value ) ? trim( $value ) : '';

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $length );
		}

		return substr( $value, 0, $length );
	}

	/**
	 * Build a short, log-searchable reference.
	 *
	 * @return string
	 */
	private static function reference(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return 'sakura-' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
		}

		return 'sakura-' . substr( md5( uniqid( '', true ) ), 0, 12 );
	}
}
