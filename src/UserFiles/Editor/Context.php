<?php
/**
 * Where the editor panel is allowed to appear.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Nboke\UserFiles\Editor;

use Nboke\UserFiles\Capabilities;
use Nboke\UserFiles\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Two Zibll screens, one editor id.
 */
final class Context {

	/**
	 * TinyMCE / textarea id used by both screens.
	 */
	public const EDITOR_ID = 'post_content';

	/**
	 * Whether this request renders one of the two writing screens.
	 */
	public static function is_screen(): bool {
		if ( is_admin() ) {
			return false;
		}

		if ( function_exists( 'is_page_template' ) && is_page_template( 'pages/newposts.php' ) ) {
			return true;
		}

		return self::is_posts_edit();
	}

	/**
	 * Which writing screen this is, for layout decisions in the shell.
	 *
	 * @return string article|posts|''.
	 */
	public static function screen(): string {
		if ( is_admin() ) {
			return '';
		}

		if ( function_exists( 'is_page_template' ) && is_page_template( 'pages/newposts.php' ) ) {
			return 'article';
		}

		return self::is_posts_edit() ? 'posts' : '';
	}

	/**
	 * Whether this is Zibll's BBS post editor.
	 *
	 * The normal route sets `forum_post_edit` to 'add' or a post id. Some
	 * rewrite/cache combinations serve the same template without exposing the
	 * public query var, so fall back to the request path. That is the difference
	 * between the article editor and the post editor actually getting the
	 * panel on those sites.
	 *
	 * @return bool
	 */
	public static function is_posts_edit(): bool {
		$var = get_query_var( 'forum_post_edit' );

		if ( null !== $var && false !== $var && '' !== $var ) {
			return true;
		}

		return self::path_is_posts_edit();
	}

	/**
	 * Match the post editor path, respecting the theme's custom rewrite slug.
	 *
	 * @return bool
	 */
	private static function path_is_posts_edit(): bool {
		$slug = 'posts-edit';

		if ( isset( $GLOBALS['zib_bbs'] ) && is_object( $GLOBALS['zib_bbs'] ) ) {
			$custom = $GLOBALS['zib_bbs']->posts_edit_rewrite_slug ?? '';

			if ( is_string( $custom ) && '' !== trim( $custom, '/' ) ) {
				$slug = trim( $custom, '/' );
			}
		}

		$request = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		$path    = wp_parse_url( $request, PHP_URL_PATH );
		$home    = wp_parse_url( home_url( '/' ), PHP_URL_PATH );

		if ( ! is_string( $path ) ) {
			return false;
		}

		$home = is_string( $home ) ? '/' . trim( $home, '/' ) : '/';

		if ( '/' !== $home ) {
			if ( 0 !== strpos( $path, $home ) ) {
				return false;
			}

			$path = substr( $path, strlen( $home ) );
		}

		$path = trim( $path, '/' );

		return $path === $slug || 0 === strpos( $path, $slug . '/' );
	}

	/**
	 * Desktop only: the panel needs 400px and the theme's mobile toolbar has no
	 * room for another button.
	 */
	public static function is_desktop(): bool {
		return ! wp_is_mobile();
	}

	/**
	 * Full gate: right screen, desktop, logged in, may manage own files and the
	 * editor switch is on.
	 */
	public static function allows(): bool {
		return self::is_screen()
			&& self::is_desktop()
			&& is_user_logged_in()
			&& current_user_can( Capabilities::MANAGE_OWN )
			&& Settings::editor_enabled();
	}
}
