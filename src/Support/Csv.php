<?php
/**
 * Shared CSV writer for the admin exports.
 *
 * Two things every export has to get right, and both had been wrong:
 *
 * 1. Excel on a Chinese Windows reads a BOM-less UTF-8 file as the local ANSI
 *    code page, so every Chinese cell turns to mojibake. A UTF-8 BOM fixes it
 *    without touching the data.
 * 2. Timestamps are stored in GMT. Printing them raw makes the file disagree
 *    with the screen by the site's UTC offset (8 hours here), which reads like
 *    corrupted data rather than a timezone. The writer converts to the site's
 *    timezone the same way wp_date() does on the page.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Streams rows to the browser as an Excel-friendly CSV.
 */
final class Csv {

	/**
	 * Send the response headers and the BOM, then return the stream.
	 *
	 * @param string $filename Download filename.
	 * @return resource|null
	 */
	public static function open( string $filename ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$out = fopen( 'php://output', 'wb' );
		if ( false === $out ) {
			return null;
		}

		// The BOM is what tells Excel this is UTF-8 rather than the ANSI code page.
		fwrite( $out, "\xEF\xBB\xBF" );

		return $out;
	}

	/**
	 * Write one row.
	 *
	 * @param resource          $out   Stream from open().
	 * @param array<int,scalar> $cells Cells in column order.
	 * @return void
	 */
	public static function row( $out, array $cells ): void {
		fputcsv( $out, $cells, ',', '"', '' );
	}

	/**
	 * Convert one stored GMT timestamp for display in the site timezone.
	 *
	 * Unknown or placeholder values keep their original text so a reader can see
	 * that the value was missing rather than getting a wrong date.
	 *
	 * @param string $value Stored `Y-m-d H:i:s` GMT value, possibly empty.
	 * @return string
	 */
	public static function local_time( string $value ): string {
		$value = trim( $value );

		if ( '' === $value || str_starts_with( $value, '0000-00-00' ) || str_starts_with( $value, '1970-01-01' ) ) {
			return '';
		}

		$stamp = strtotime( $value . ' UTC' );
		if ( false === $stamp ) {
			return $value;
		}

		return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i:s', $stamp ) : gmdate( 'Y-m-d H:i:s', $stamp );
	}
}
