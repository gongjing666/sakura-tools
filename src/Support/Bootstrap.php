<?php
/**
 * Shared encoder for first-paint bootstrap JSON.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Encodes page bootstrap data and fails loudly instead of echoing an empty node.
 *
 * `wp_json_encode()` returns false when a payload contains invalid UTF-8 or an
 * unsupported value. Printing that false leaves a script node React interprets
 * as `{}`, so the page silently loses its data. The shared encoder records the
 * failure with a reference and stops the page with a 500 instead.
 */
final class Bootstrap {

	/**
	 * Default JSON flags for a script-embedded document.
	 */
	private const FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

	/**
	 * Encode bootstrap data or fail with a searchable reference.
	 *
	 * @param mixed       $data      Bootstrap payload.
	 * @param string      $script_id Script element id used for diagnostics.
	 * @param string      $page      Page id; falls back to `payload.page.id`.
	 * @param string      $context   Explicit event context; derived from the page otherwise.
	 * @param int|null    $flags     Optional JSON flags.
	 * @return string Encoded JSON.
	 */
	public static function encode( $data, string $script_id, string $page = '', string $context = '', ?int $flags = null ): string {
		$encoded = wp_json_encode( $data, $flags ?? self::FLAGS );

		if ( false !== $encoded ) {
			return $encoded;
		}

		if ( '' === $page ) {
			$page = self::page_id( $data );
		}

		if ( '' === $context ) {
			$context = self::default_context( $page );
		}

		$reference = Error_Logger::exception(
			$context,
			new \RuntimeException( json_last_error_msg() ),
			array(
				'page'   => $page,
				'script' => $script_id,
				'keys'   => is_array( $data ) ? array_keys( $data ) : array(),
				'user'   => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			)
		);

		if ( function_exists( 'wp_die' ) ) {
			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: searchable error reference. */
						__( '页面数据编码失败，请查看站点错误日志。错误编号：%s', 'sakura-imgopt' ),
						$reference
					)
				),
				esc_html__( '页面加载失败', 'sakura-imgopt' ),
				array( 'response' => 500 )
			);
		}

		return '';
	}

	/**
	 * Read the page id from a payload whose `page` group carries it.
	 *
	 * @param mixed $data Bootstrap payload.
	 * @return string
	 */
	private static function page_id( $data ): string {
		if ( ! is_array( $data ) || ! isset( $data['page'] ) || ! is_array( $data['page'] ) ) {
			return '';
		}

		return isset( $data['page']['id'] ) ? (string) $data['page']['id'] : '';
	}

	/**
	 * Build the default event context for a page id.
	 *
	 * @param string $page Page id.
	 * @return string
	 */
	private static function default_context( string $page ): string {
		$module = 'admin-page';

		if ( 'system-settings' === $page ) {
			$module = 'system-settings';
		} elseif ( str_starts_with( $page, 'image-' ) ) {
			$module = 'image';
		} elseif ( str_starts_with( $page, 'storage-' ) ) {
			$module = 's3';
		} elseif ( str_starts_with( $page, 'files-' ) ) {
			$module = 'user-files';
		} elseif ( str_starts_with( $page, 'zibll-' ) ) {
			$module = 'zibll';
		} elseif ( str_starts_with( $page, 'lottery-' ) ) {
			$module = 'lottery';
		}

		return $module . '/admin/bootstrap-encode';
	}
}
