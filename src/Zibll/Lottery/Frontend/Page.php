<?php
/**
 * Lottery front entry: a WordPress page using a plugin-owned page template.
 *
 * The entry used to be a bare rewrite (/lucky answered with a template_redirect
 * shell) and, for one beta, also a `[sakura_lottery]` shortcode. Both are gone:
 * the lottery is now an ordinary page that the site owner creates and assigns
 * the "抽奖中心（沉浸式）" template to, exactly like any other WordPress page.
 *
 * This class owns the three pieces that still need code:
 *
 * - the page template itself (`sakura-lottery-center.php`), registered through
 *   `theme_page_templates` and resolved through `template_include`, so page.php
 *   never wraps the island in its title header, article box, sidebar or
 *   comments — the theme prints only its header and footer;
 * - asset loading, but only on a page that actually uses the template;
 * - discovery of that page (`sakura_lottery_page_id`), used for the environment
 *   check, the repair action and the links the plugin sends (user center,
 *   fulfillment messages). A page created by the retired Site Enhance plugin
 *   (`zse-lottery-center.php`) is adopted and re-stamped with the new template.
 *
 * Routes removed: the old rewrite rule is deleted from the stored rules once
 * (`sakura_lottery_rewrite_version` is the marker), so /lucky resolves through
 * WordPress' ordinary page rewrite from then on.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Frontend;

use Sakura\ImageOptimizer\Support\Hook_Loader;
use WP_Post;

/**
 * Registers the page template and finds the page that uses it.
 */
final class Page {

	/**
	 * Page template file name used as the `_wp_page_template` value.
	 */
	public const TEMPLATE = 'sakura-lottery-center.php';

	/**
	 * Template slug shipped by the retired Zibll Site Enhance plugin.
	 */
	public const LEGACY_TEMPLATE = 'zse-lottery-center.php';

	/**
	 * Option holding the canonical page id.
	 */
	public const OPTION = 'sakura_lottery_page_id';

	/**
	 * Preferred page slug; also the historical /lucky URL.
	 */
	public const SLUG = 'lucky';

	/**
	 * Marker left by the removed /lucky rewrite; its presence means the stored
	 * rewrite rules still contain the plugin rule and must be rebuilt once.
	 */
	public const LEGACY_ROUTE_OPTION = 'sakura_lottery_rewrite_version';

	/**
	 * Transient marking "no template page found", so admin requests do not run
	 * the adoption query on every load.
	 */
	public const MISS_TRANSIENT = 'sakura_lottery_page_miss';

	/**
	 * Cached resolution: null = not resolved yet, 0 = no page.
	 *
	 * @var int|null
	 */
	private static ?int $resolved = null;

	/**
	 * Register hooks.
	 *
	 * @param Hook_Loader $hooks Hook loader.
	 * @return void
	 */
	public static function register_hooks( Hook_Loader $hooks ): void {
		$hooks->add_filter( 'theme_page_templates', array( __CLASS__, 'templates' ), 10, 3 );
		$hooks->add_filter( 'template_include', array( __CLASS__, 'template_include' ) );
		$hooks->add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		$hooks->add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue' ) );
		$hooks->add_action( 'admin_init', array( __CLASS__, 'maybe_drop_legacy_route' ) );
		$hooks->add_action( 'admin_init', array( __CLASS__, 'maybe_adopt' ) );
	}

	/**
	 * Add the template to the page editor's template dropdown.
	 *
	 * @param array<string,string> $templates Registered page templates.
	 * @param mixed                $theme     Theme object (unused).
	 * @param mixed                $post      Post being inspected (unused).
	 * @return array<string,string>
	 */
	public static function templates( array $templates, $theme = null, $post = null ): array {
		$templates[ self::TEMPLATE ] = __( '抽奖中心（沉浸式）', 'sakura-imgopt' );

		return $templates;
	}

	/**
	 * Render the plugin template instead of the theme's page.php.
	 *
	 * @param string $template Located template path.
	 * @return string
	 */
	public static function template_include( $template ) {
		if ( ! is_string( $template ) || ! function_exists( 'is_page' ) || ! is_page() ) {
			return $template;
		}

		$slug = (string) get_page_template_slug( get_queried_object_id() );

		if ( ! in_array( $slug, array( self::TEMPLATE, self::LEGACY_TEMPLATE ), true ) ) {
			return $template;
		}

		$view = SAKURA_TOOLS_PATH . 'includes/views/lottery-page.php';

		return is_readable( $view ) ? $view : $template;
	}

	/**
	 * Enqueue the island only on a page assigned to the lottery template.
	 *
	 * @return void
	 */
	public static function maybe_enqueue(): void {
		if ( ! self::is_entry() ) {
			return;
		}

		Assets::enqueue();
	}

	/**
	 * Whether the current request is a page using the lottery template.
	 *
	 * @return bool
	 */
	public static function is_entry(): bool {
		if ( ! function_exists( 'is_page_template' ) ) {
			return false;
		}

		return is_page_template( self::TEMPLATE ) || is_page_template( self::LEGACY_TEMPLATE );
	}

	/**
	 * Mark the body so the theme's multi-function header can be suppressed.
	 *
	 * The hero (header slider + search + icon cards) is printed by the theme's
	 * header.php for every page whose query matches its display rule; a page
	 * template cannot remove it, so the stylesheet hides it for this body class.
	 *
	 * @param array<int,string> $classes Body classes.
	 * @return array<int,string>
	 */
	public static function body_class( array $classes ): array {
		if ( ! self::is_entry() ) {
			return $classes;
		}

		$classes[] = 'sakura-lottery-page-body';

		return array_values( array_unique( $classes ) );
	}

	/**
	 * Canonical lottery page id, 0 when no page uses the template yet.
	 *
	 * Reads the saved id only: a page scan on every front-end request would run
	 * a meta query on sites that never assigned the template. Discovery and
	 * creation go through maybe_adopt() and ensure_page().
	 *
	 * @return int
	 */
	public static function page_id(): int {
		if ( null !== self::$resolved ) {
			return self::$resolved;
		}

		$stored = (int) get_option( self::OPTION, 0 );

		self::$resolved = $stored > 0 && self::is_published_page( $stored ) ? $stored : 0;

		return self::$resolved;
	}

	/**
	 * Adopt a page that already carries the template, once per admin visit.
	 *
	 * Keeps the retired plugin's page id, menu entries and analytics; bounded to
	 * managers, to installs without a stored id, and to one meta query per hour
	 * when there is nothing to adopt.
	 *
	 * @return void
	 */
	public static function maybe_adopt(): void {
		if ( self::page_id() > 0 ) {
			return;
		}

		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( get_transient( self::MISS_TRANSIENT ) ) {
			return;
		}

		$adopted = self::find_template_page();

		if ( $adopted < 1 ) {
			set_transient( self::MISS_TRANSIENT, '1', HOUR_IN_SECONDS );

			return;
		}

		delete_transient( self::MISS_TRANSIENT );
		self::stamp( $adopted );
		update_option( self::OPTION, $adopted, false );
		self::$resolved = $adopted;
	}

	/**
	 * Create or repair the page that carries the template.
	 *
	 * Adopts the retired plugin's page when it still exists, otherwise creates a
	 * published page at /lucky. Used by the environment repair action; sites
	 * that build the page by hand only need to pick the template in the editor.
	 *
	 * @return int Page id, 0 when WordPress cannot write pages.
	 */
	public static function ensure_page(): int {
		$id = self::page_id();

		if ( $id > 0 ) {
			self::stamp( $id );

			return $id;
		}

		$adopted = self::find_template_page();

		if ( $adopted > 0 ) {
			self::stamp( $adopted );
			update_option( self::OPTION, $adopted, false );
			delete_transient( self::MISS_TRANSIENT );
			self::$resolved = $adopted;
			self::flush();

			return $adopted;
		}

		if ( ! function_exists( 'wp_insert_post' ) ) {
			return 0;
		}

		$created = wp_insert_post(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_title'     => __( '幸运游乐场', 'sakura-imgopt' ),
				'post_name'      => self::SLUG,
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
				'meta_input'     => array( '_wp_page_template' => self::TEMPLATE ),
			),
			true
		);

		if ( is_wp_error( $created ) || (int) $created < 1 ) {
			return 0;
		}

		update_option( self::OPTION, (int) $created, false );
		delete_transient( self::MISS_TRANSIENT );
		self::$resolved = (int) $created;
		self::flush();

		return (int) $created;
	}

	/**
	 * Canonical page permalink, empty when no page uses the template yet.
	 *
	 * @return string
	 */
	public static function entry_url(): string {
		$id = self::page_id();

		if ( $id < 1 ) {
			return '';
		}

		$url = get_permalink( $id );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Drop the pointer and detach the template before the plugin disappears.
	 *
	 * The page itself is content: an editor may have put copy, blocks or
	 * featured images in it, so uninstall never deletes or trashes it. Only the
	 * option that points at it and the `_wp_page_template` reference (a file
	 * that is about to vanish) belong to this plugin.
	 *
	 * @return void
	 */
	public static function forget(): void {
		// Read the pointer directly: page_id() may hold a request-scoped 0 from
		// an earlier resolve (for example a site where the page was trashed),
		// and the uninstall path must still detach the template.
		$id = (int) get_option( self::OPTION, 0 );

		delete_option( self::OPTION );
		delete_transient( self::MISS_TRANSIENT );
		self::$resolved = null;

		if ( $id > 0 && function_exists( 'delete_post_meta' ) ) {
			delete_post_meta( $id, '_wp_page_template' );
		}
	}

	/**
	 * Forget the cached id and drop the removed /lucky rewrite rule.
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$resolved = null;

		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::LEGACY_ROUTE_OPTION );
		}

		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}
	}

	/**
	 * Rebuild the stored rewrite rules once for installs that still carry the
	 * removed /lucky rule.
	 *
	 * The old rule pointed index.php at a query var this version no longer
	 * handles; without a rebuild /lucky would render the blog home. The marker
	 * is deleted before flushing so this runs once.
	 *
	 * @return void
	 */
	public static function maybe_drop_legacy_route(): void {
		if ( ! function_exists( 'get_option' ) ) {
			return;
		}

		if ( false === get_option( self::LEGACY_ROUTE_OPTION, false ) ) {
			return;
		}

		self::flush();
	}

	/**
	 * Set the template on an adopted page (and publish it when needed).
	 *
	 * @param int $id Page id.
	 * @return void
	 */
	private static function stamp( int $id ): void {
		if ( ! self::is_published_page( $id ) && function_exists( 'wp_update_post' ) ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => 'publish',
				)
			);
		}

		if ( (string) get_page_template_slug( $id ) !== self::TEMPLATE && function_exists( 'update_post_meta' ) ) {
			update_post_meta( $id, '_wp_page_template', self::TEMPLATE );
		}
	}

	/**
	 * Page ids carrying either template slug.
	 *
	 * @return int
	 */
	private static function find_template_page(): int {
		if ( ! function_exists( 'get_posts' ) ) {
			return 0;
		}

		$ids = get_posts(
			array(
				'post_type'              => 'page',
				'post_status'            => 'publish',
				'numberposts'            => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One-off bootstrap lookup.
					array(
						'key'     => '_wp_page_template',
						'value'   => array( self::TEMPLATE, self::LEGACY_TEMPLATE ),
						'compare' => 'IN',
					),
				),
			)
		);

		return isset( $ids[0] ) ? (int) $ids[0] : 0;
	}

	/**
	 * Whether the id is a published page.
	 *
	 * @param int $id Post id.
	 * @return bool
	 */
	private static function is_published_page( int $id ): bool {
		if ( $id < 1 || ! function_exists( 'get_post_status' ) ) {
			return false;
		}

		return 'publish' === get_post_status( $id ) && 'page' === get_post_type( $id );
	}
}
