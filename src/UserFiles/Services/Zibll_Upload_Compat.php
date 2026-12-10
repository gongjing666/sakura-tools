<?php
/**
 * Zibll upload permission bridge: read theme values, write them back in the
 * shape the theme expects, and turn the plugin allow-list into upload_mimes.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Nboke\UserFiles\Services;

use Nboke\UserFiles\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * One compatibility surface for the theme's "功能权限/上传权限" tab.
 *
 * The theme stores three role repeaters (image/video/file size), one scalar
 * batch count and a per-role allow/prohibit list of "ext=mime" pairs. The
 * plugin keeps its own allow-list; this class makes the two agree without
 * letting the theme expand the plugin's security boundary.
 */
final class Zibll_Upload_Compat {

	/**
	 * Always-prohibited types, even when a third party adds them after the
	 * theme filter. The plugin never lets these through its own uploader.
	 *
	 * @var array<string,string>
	 */
	private const DANGEROUS = array(
		'svg'   => 'image/svg+xml',
		'html'  => 'text/html',
		'htm'   => 'text/html',
		'js'    => 'application/javascript',
		'php'   => 'application/x-httpd-php',
		'phtml' => 'application/x-httpd-php',
	);

	/**
	 * Theme option.
	 */
	private const OPTION = 'zibll_options';

	/**
	 * Theme upload guard key.
	 */
	private const GUARD = 'brush_limit_upload';

	/**
	 * Plugin field => [theme option, repeater type].
	 *
	 * Only the two rows the theme ships with are edited from the plugin; any
	 * custom role rows are preserved by set_row().
	 *
	 * @var array<string, array{0:string,1:string}>
	 */
	private const SIZE_FIELDS = array(
		'zibll_image_default' => array( 'upload_img_size', 'default' ),
		'zibll_video_default' => array( 'upload_video_size', 'default' ),
		'zibll_file_default'  => array( 'upload_file_size', 'default' ),
		'zibll_image_admin'   => array( 'upload_img_size', 'admin' ),
		'zibll_video_admin'   => array( 'upload_video_size', 'admin' ),
		'zibll_file_admin'    => array( 'upload_file_size', 'admin' ),
	);

	/**
	 * Whether this is a Zibll site with the expected helpers.
	 *
	 * The function guard keeps unit tests (and non-Zibll themes with the same
	 * class name) away from the theme bridge.
	 */
	public static function is_active(): bool {
		if ( ! function_exists( 'zib_get_user_can_number' ) || ! class_exists( Zibll_Bridge::class ) ) {
			return false;
		}

		return Zibll_Bridge::instance()->is_zibll_theme();
	}

	/**
	 * Current theme values in the shape the settings card uses.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function state(): ?array {
		if ( ! self::is_active() ) {
			return null;
		}

		$options = self::options();

		if ( null === $options ) {
			return null;
		}

		$sizes = array();

		foreach ( array( 'default' => __( '默认角色', 'sakura-imgopt' ), 'admin' => __( '管理员', 'sakura-imgopt' ) ) as $type => $label ) {
			$sizes[] = array(
				'key'   => $type,
				'label' => $label,
				'image' => self::row_value( $options['upload_img_size'] ?? array(), $type ),
				'video' => self::row_value( $options['upload_video_size'] ?? array(), $type ),
				'file'  => self::row_value( $options['upload_file_size'] ?? array(), $type ),
			);
		}

		$batch = isset( $options['image_upload_multiple'] ) && is_scalar( $options['image_upload_multiple'] )
			? max( 0, min( 100, (int) $options['image_upload_multiple'] ) )
			: 6;

		return array(
			'source'   => __( '子比主题', 'sakura-imgopt' ),
			'sizeUnit' => 'MB',
			'sizes'    => $sizes,
			'batch'   => $batch,
			'follow'  => ! empty( Settings::get()['zibll_follow_sizes'] ),
			'allowed' => count( (array) ( Settings::get()['allowed_types'] ?? array() ) ),
		);
	}

	/**
	 * Validate the six size fields and the batch count.
	 *
	 * @param array<string,mixed> $fields Submitted settings-card fields.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function normalize( array $fields ): array|WP_Error {
		$out = array();

		foreach ( self::SIZE_FIELDS as $field => $target ) {
			if ( ! array_key_exists( $field, $fields ) ) {
				continue;
			}

			if ( ! is_scalar( $fields[ $field ] ) || '' === (string) $fields[ $field ] ) {
				return new WP_Error(
					'sufm_zibll_size',
					__( '子比大小必须是数字。', 'sakura-imgopt' ),
					array( 'status' => 400 )
				);
			}

			$out[ $field ] = (float) max( 0, min( 100000, (float) $fields[ $field ] ) );
		}

		if ( array_key_exists( 'zibll_batch', $fields ) ) {
			if ( ! is_scalar( $fields['zibll_batch'] ) || '' === (string) $fields['zibll_batch'] ) {
				return new WP_Error(
					'sufm_zibll_batch',
					__( '子比图片批量上限必须是数字。', 'sakura-imgopt' ),
					array( 'status' => 400 )
				);
			}

			$out['zibll_batch'] = max( 0, min( 100, (int) $fields['zibll_batch'] ) );
		}

		return $out;
	}

	/**
	 * Write the compatibility fields plus the derived format rules and
	 * frequency guard into the theme option.
	 *
	 * @param array<string,mixed> $normalized Output of normalize().
	 * @param array<string,mixed> $settings   Sanitised plugin settings.
	 * @return true|WP_Error
	 */
	public static function apply( array $normalized, array $settings ): true|WP_Error {
		if ( ! self::is_active() ) {
			return true;
		}

		$options = self::options();

		if ( null === $options ) {
			return new WP_Error(
				'sufm_zibll_options',
				__( '读取不到子比主题设置，无法同步上传权限。', 'sakura-imgopt' ),
				array( 'status' => 500 )
			);
		}

		foreach ( self::SIZE_FIELDS as $field => $target ) {
			if ( ! array_key_exists( $field, $normalized ) ) {
				continue;
			}

			list( $option, $type ) = $target;
			$options[ $option ]   = self::set_row(
				isset( $options[ $option ] ) && is_array( $options[ $option ] ) ? $options[ $option ] : array(),
				$type,
				(float) $normalized[ $field ]
			);
		}

		if ( array_key_exists( 'zibll_batch', $normalized ) ) {
			$options['image_upload_multiple'] = (string) (int) $normalized['zibll_batch'];
		}

		$options['upload_file_mimes'] = self::format_rows( (array) ( $settings['allowed_types'] ?? array() ) );

		$guard = isset( $options[ self::GUARD ] ) && is_array( $options[ self::GUARD ] ) ? $options[ self::GUARD ] : array();
		$guard['minutes_10'] = (string) max( 0, (int) ( $settings['theme_upload_limit_ten_minutes'] ?? 0 ) );
		$guard['day_1']      = (string) max( 0, (int) ( $settings['theme_upload_limit_day'] ?? 0 ) );
		$options[ self::GUARD ] = $guard;

		update_option( self::OPTION, $options, false );

		return true;
	}

	/**
	 * Theme role limit for one MIME family, in bytes; 0 means no limit.
	 *
	 * @param int    $user_id User id.
	 * @param string $mime    MIME type.
	 * @return int
	 */
	public static function max_upload_bytes( int $user_id, string $mime ): int {
		if ( ! self::is_active() || ! function_exists( 'zib_get_user_can_number' ) ) {
			return 0;
		}

		$type = str_starts_with( $mime, 'image/' ) ? 'upload_img_size' : ( str_starts_with( $mime, 'video/' ) ? 'upload_video_size' : 'upload_file_size' );
		$mb   = (float) zib_get_user_can_number( $user_id, $type, 0 );

		return $mb > 0 ? (int) round( $mb * 1024 * 1024 ) : 0;
	}

	/**
	 * Convert the plugin MIME allow-list into the theme's "ext=mime" rows.
	 *
	 * The theme adds allow pairs to upload_mimes and removes prohibit pairs.
	 * Prohibiting every core type the plugin does not allow makes the theme
	 * editor use the same visible set instead of silently keeping extra core
	 * formats. The theme's old admin-only SVG row is deliberately replaced.
	 *
	 * @param array<int,string> $allowed Allowed MIME list.
	 * @return array<int,array<string,string>>
	 */
	public static function format_rows( array $allowed ): array {
		$allowed = array_values( array_filter( array_map( 'strtolower', array_map( 'strval', $allowed ) ) ) );
		$map     = Settings::extensions_map();
		$allow   = array();
		$seen    = array();

		foreach ( $map as $mime => $extensions ) {
			if ( ! in_array( $mime, $allowed, true ) ) {
				continue;
			}

			foreach ( $extensions as $extension ) {
				$allow[ $extension ] = $mime;
			}
		}

		$prohibit = self::DANGEROUS;

		if ( function_exists( 'wp_get_mime_types' ) ) {
			foreach ( wp_get_mime_types() as $extensions => $mime ) {
				$mime = strtolower( (string) $mime );

				if ( in_array( $mime, $allowed, true ) || isset( $seen[ $mime ] ) ) {
					continue;
				}

				$seen[ $mime ] = true;
				$parts         = explode( '|', (string) $extensions );
				$extension     = (string) ( $parts[0] ?? '' );

				if ( '' !== $extension ) {
					$prohibit[ $extension ] = $mime;
				}
			}
		}

		return array(
			array(
				'type'    => 'all',
				'pattern' => 'allow',
				'val'     => self::pairs( $allow ),
			),
			array(
				'type'    => 'all',
				'pattern' => 'prohibit',
				'val'     => self::pairs( $prohibit ),
			),
		);
	}

	/**
	 * Theme option as an array, or null when the theme is not configured.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function options(): ?array {
		$options = get_option( self::OPTION );

		return is_array( $options ) ? $options : null;
	}

	/**
	 * One repeater row's value.
	 *
	 * @param mixed  $rows Repeater rows.
	 * @param string $type Row type.
	 * @return float
	 */
	private static function row_value( mixed $rows, string $type ): float {
		if ( ! is_array( $rows ) ) {
			return 0.0;
		}

		foreach ( $rows as $row ) {
			if ( is_array( $row ) && (string) ( $row['type'] ?? '' ) === $type && isset( $row['val'] ) ) {
				return max( 0.0, (float) $row['val'] );
			}
		}

		return 0.0;
	}

	/**
	 * Set or append one repeater row, preserving custom role rows.
	 *
	 * @param array<int,mixed> $rows  Rows.
	 * @param string           $type  Row type.
	 * @param float            $value Megabytes.
	 * @return array<int,array<string,string>>
	 */
	private static function set_row( array $rows, string $type, float $value ): array {
		$found = false;

		foreach ( $rows as $index => $row ) {
			if ( is_array( $row ) && (string) ( $row['type'] ?? '' ) === $type ) {
				$rows[ $index ]['val'] = (string) round( $value, 2 );
				$found                 = true;
			}
		}

		if ( ! $found ) {
			$rows[] = array(
				'type' => $type,
				'val'  => (string) round( $value, 2 ),
			);
		}

		return array_values( $rows );
	}

	/**
	 * "ext=mime" pairs joined for the theme textarea.
	 *
	 * @param array<string,string> $pairs Extension => MIME.
	 * @return string
	 */
	private static function pairs( array $pairs ): string {
		$out = array();

		foreach ( $pairs as $extension => $mime ) {
			$out[] = $extension . '=' . $mime;
		}

		return implode( ',', $out );
	}
}
