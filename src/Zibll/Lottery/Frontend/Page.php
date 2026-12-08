<?php
/**
 * Lottery front entry as a real WordPress page.
 *
 * The original entry was a bare rewrite: /lucky answered with a
 * template_redirect shell, so the lottery had no page behind it. That worked,
 * but the request resolved as the blog home (body class `home`, `is_home()`
 * true), which made the theme apply its home-page chrome to the lottery and
 * left no editable, linkable, indexable page for menus and SEO.
 *
 * This class makes the lottery a first-class page:
 *
 * - a page template (`sakura-lottery-center.php`) registered by the plugin via
 *   `theme_page_templates` and resolved by `template_include`, so the island is
 *   rendered exactly like the old shell (theme header + footer only) and page.php
 *   never wraps it in its title header, article box, sidebar or comments;
 * - a `[sakura_lottery]` shortcode for themes or pages that prefer embedding
 *   the island inside normal page content;
 * - one canonical page per site (`sakura_lottery_page_id`), created by the
 *   environment repair action or adopted from a page that already carries the
 *   template (including the retired `zse-lottery-center.php` slug).
 *
 * The /lucky rewrite stays as the fallback while no page exists, and the route
 * redirects to the page once one does. When the page itself lives at /lucky the
 * route yields to WordPress' page rewrite instead of shadowing it.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Frontend;

use Sakura\ImageOptimizer\Support\Hook_Loader;
use Sakura\ImageOptimizer\Zibll\Lottery\Module;
use WP_Post;

/**
 * Registers the page template, the shortcode and the canonical page.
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
	 * Shortcode tag.
	 */
	public const SHORTCODE = 'sakura_lottery';

	/**
	 * Option holding the canonical page id.
	 */
	public const OPTION = 'sakura_lottery_page_id';

	/**
	 * Preferred page slug, which keeps the historical /lucky URL.
	 */
	public const SLUG = 'lucky';

	/**
	 * Transient marking "no template page found", so admin requests do not run
	 * the adoption query on every load.
	 */
	private const MISS_TRANSIENT = 'sakura_lottery_page_miss';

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
		$hooks->add_action( 'init', array( __CLASS__, 'register_shortcode' ) );
		$hooks->add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue' ) );
		$hooks->add_action( 'admin_init', array( __CLASS__, 'maybe_adopt' ) );
	}

	/**
	 * Add the template to the page editor's template dropdown.
	 *
	 * @param array<string,string> $templates Registered page templates.
	 * @param mixed                $theme     Theme object (unused).
	 * @param mixed                $post      Post being edited (unused).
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
	 * Register `[sakura_lottery]`.
	 *
	 * @return void
	 */
	public static function register_shortcode(): void {
		if ( function_exists( 'add_shortcode' ) ) {
			add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		}
	}

	/**
	 * Shortcode output: the same shell the template prints, without header/footer.
	 *
	 * @return string
	 */
	public static function shortcode(): string {
		static $printed = false;

		if ( $printed ) {
			return '';
		}

		$printed = true;

		self::maybe_enqueue();

		ob_start();
		require SAKURA_TOOLS_PATH . 'includes/views/lottery-shell.php';

		return (string) ob_get_clean();
	}

	/**
	 * Enqueue the island only on the entry screen.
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
	 * Whether the current request renders the lottery island.
	 *
	 * @return bool
	 */
	public static function is_entry(): bool {
		if ( function_exists( 'get_query_var' ) && get_query_var( Module::QUERY_VAR ) ) {
			return true;
		}

		if ( function_exists( 'is_page_template' ) && ( is_page_template( self::TEMPLATE ) || is_page_template( self::LEGACY_TEMPLATE ) ) ) {
			return true;
		}

		if ( ! function_exists( 'is_singular' ) || ! is_singular() ) {
			return false;
		}

		$post = get_post();

		return $post instanceof WP_Post
			&& function_exists( 'has_shortcode' )
			&& has_shortcode( (string) $post->post_content, self::SHORTCODE );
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

		if ( is_page_template( self::TEMPLATE ) || is_page_template( self::LEGACY_TEMPLATE ) ) {
			$classes[] = 'sakura-lottery-template-body';
		}

		return array_values( array_unique( $classes ) );
	}

	/**
	 * Canonical lottery page id, 0 when the site still uses the route.
	 *
	 * Reads the saved id only: a page scan on every front-end request would run
	 * a meta query on sites that never create a page. Adoption and creation go
	 * through ensure_page(), which the environment repair action and the
	 * admin-only maybe_adopt() call.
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
	 * Upgrading an install that used the retired plugin kept its page (id, menu
	 * entries, analytics); picking it up here means the first admin request
	 * after the upgrade switches the entry to that page without a manual step.
	 * Bounded to managers and to installs without a stored id.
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
		self::refresh_rewrites();
	}

	/**
	 * Create or repair the canonical page.
	 *
	 * Adopts an existing page (template page or /lucky page) before creating a
	 * new one, so upgrading an install that already had the retired plugin's
	 * page keeps its id, menu links and analytics history.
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
			delete_transient( self::MISS_TRANSIENT );
			self::stamp( $adopted );
			update_option( self::OPTION, $adopted, false );
			self::$resolved = $adopted;
			self::refresh_rewrites();

			return $adopted;
		}

		$existing = self::find_page_by_slug();

		if ( $existing > 0 ) {
			delete_transient( self::MISS_TRANSIENT );
			self::stamp( $existing );
			update_option( self::OPTION, $existing, false );
			self::$resolved = $existing;
			self::refresh_rewrites();

			return $existing;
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
				'post_content'   => '[' . self::SHORTCODE . ']',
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
		self::refresh_rewrites();

		return (int) $created;
	}

	/**
	 * Canonical page permalink, empty when the site still uses the route.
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
	 * The historical route path, always `/lucky/`.
	 *
	 * @return string
	 */
	public static function route_path(): string {
		return (string) wp_parse_url( home_url( '/lucky/' ), PHP_URL_PATH );
	}

	/**
	 * Whether the canonical page owns the historical /lucky path.
	 *
	 * @return bool
	 */
	public static function owns_route(): bool {
		$url = self::entry_url();

		if ( '' === $url ) {
			return false;
		}

		$page_path = (string) wp_parse_url( $url, PHP_URL_PATH );

		return '' !== $page_path && untrailingslashit( $page_path ) === untrailingslashit( self::route_path() );
	}

	/**
	 * Forget the cached resolution and refresh rewrite rules.
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$resolved = null;

		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}
	}

	/**
	 * Ask the next request to rebuild the rewrite rules.
	 *
	 * A page created during this request cannot be flushed now: the plugin's
	 * /lucky rule was already queued at init (when the page did not exist yet)
	 * and flushing would persist it again. Blanking the mode marker makes the
	 * next init rebuild the rules in the new mode, without the stale rule.
	 *
	 * @return void
	 */
	public static function refresh_rewrites(): void {
		self::$resolved = null;

		if ( function_exists( 'update_option' ) ) {
			update_option( Module::REWRITE_OPTION, '', false );
		}
	}

	/**
	 * Set the template (and a fallback shortcode) on an adopted page.
	 *
	 * @param int $id Page id.
	 * @return void
	 */
	private static function stamp( int $id ): void {
		if ( ! self::is_published_page( $id ) ) {
			if ( function_exists( 'wp_update_post' ) ) {
				wp_update_post(
					array(
						'ID'          => $id,
						'post_status' => 'publish',
					)
				);
			}
		}

		if ( (string) get_page_template_slug( $id ) !== self::TEMPLATE && function_exists( 'update_post_meta' ) ) {
			update_post_meta( $id, '_wp_page_template', self::TEMPLATE );
		}

		if ( function_exists( 'get_post_field' ) && function_exists( 'wp_update_post' ) && '' === trim( (string) get_post_field( 'post_content', $id ) ) ) {
			wp_update_post(
				array(
					'ID'           => $id,
					'post_content' => '[' . self::SHORTCODE . ']',
				)
			);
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
	 * The historical /lucky page, if a site already had one without the template.
	 *
	 * Only an empty page or a page already embedding the shortcode is adopted:
	 * a site can legitimately own an unrelated page at /lucky, and hijacking it
	 * (template + content rewrite) would be destructive.
	 *
	 * @return int
	 */
	private static function find_page_by_slug(): int {
		if ( ! function_exists( 'get_page_by_path' ) ) {
			return 0;
		}

		$page = get_page_by_path( self::SLUG, OBJECT, 'page' );

		if ( ! $page instanceof WP_Post || 'publish' !== $page->post_status ) {
			return 0;
		}

		$content = trim( (string) $page->post_content );

		if ( '' !== $content && ! ( function_exists( 'has_shortcode' ) && has_shortcode( $content, self::SHORTCODE ) ) ) {
			return 0;
		}

		return (int) $page->ID;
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
