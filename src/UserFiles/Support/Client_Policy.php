<?php
/**
 * Site-wide upload policy shared by the first-paint bootstrap and REST.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Nboke\UserFiles\Support;

use Nboke\UserFiles\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One serializer for everything the file cabinet needs before the first
 * upload: limits, the MIME allow-list, its extension form and the deletion
 * notice version.
 *
 * The bootstrap (window.sufmData.policy), GET /sufm/v1/summary and
 * GET /sufm/v1/upload-policy all call build(), so the surfaces can never
 * disagree about a limit or about how a MIME maps to an extension.
 */
final class Client_Policy {

	/**
	 * The mapping table, for tests and admin diagnostics.
	 *
	 * @return array<string, array<int,string>>
	 */
	public static function extensions_map(): array {
		return Settings::extensions_map();
	}

	/**
	 * Extensions for a MIME list. Unknown MIMEs are dropped, never an empty
	 * string: the old inline array_map leaked one into the accept attribute.
	 *
	 * @param array<int,mixed> $mimes Allowed MIME types.
	 * @return array<int,string>
	 */
	public static function extensions_for( array $mimes ): array {
		$out = array();
		$map = self::extensions_map();

		foreach ( $mimes as $mime ) {
			if ( ! is_scalar( $mime ) ) {
				continue;
			}

			$mime = strtolower( trim( (string) $mime ) );

			if ( ! isset( $map[ $mime ] ) ) {
				continue;
			}

			foreach ( $map[ $mime ] as $extension ) {
				if ( ! in_array( $extension, $out, true ) ) {
					$out[] = $extension;
				}
			}
		}

		return $out;
	}

	/**
	 * Policy document shared by the bootstrap and the REST responses.
	 *
	 * @param array<string,mixed> $settings Sanitised settings.
	 * @return array<string,mixed>
	 */
	public static function build( array $settings ): array {
		$mimes = array();

		foreach ( (array) ( $settings['allowed_types'] ?? array() ) as $mime ) {
			if ( is_scalar( $mime ) && '' !== (string) $mime ) {
				$mimes[] = strtolower( (string) $mime );
			}
		}

		$mimes      = array_values( array_unique( $mimes ) );
		$extensions = self::extensions_for( $mimes );
		$cloud      = array(
			'enabled'    => false,
			'configured' => false,
			'active'     => false,
		);

		if ( class_exists( '\Sakura\ImageOptimizer\S3\Options' ) ) {
			$storage              = new \Sakura\ImageOptimizer\S3\Options();
			$cloud['enabled']     = $storage->is_enabled();
			$cloud['configured']  = $storage->is_configured();
			$cloud['active']      = $cloud['enabled'] && $cloud['configured'];
		}

		return array(
			'max_file_bytes'   => (int) ( $settings['max_file_bytes'] ?? 0 ),
			'max_user_files'   => (int) ( $settings['max_user_files'] ?? 0 ),
			'max_folder_depth' => (int) ( $settings['max_folder_depth'] ?? 0 ),
			'allowed_types'    => $mimes,
			'extensions'       => $extensions,
			'accept'           => $extensions ? '.' . implode( ',.', $extensions ) : '',
			'notice_version'   => (string) ( $settings['reference_notice_version'] ?? '' ),
			'notice_text'      => Settings::reference_notice_text(),
			'cloud'            => $cloud,
		);
	}
}
