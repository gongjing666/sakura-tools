<?php
/**
 * Front-of-site assets for the lottery page.
 *
 * One stylesheet and one bundle, enqueued only when a page uses the lottery
 * template. The bundle is built by bin/build-ui.mjs from assets/frontend/src
 * and committed, like the admin bundle.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Frontend;

/**
 * Enqueue the front page stack.
 */
final class Assets {

	/**
	 * Style handle.
	 */
	public const STYLE = 'sakura-lottery';

	/**
	 * Script handle.
	 */
	public const SCRIPT = 'sakura-lottery';

	/**
	 * User-center tab style handle.
	 */
	public const CENTER_STYLE = 'sakura-lottery-center';

	/**
	 * User-center tab script handle.
	 */
	public const CENTER_SCRIPT = 'sakura-lottery-center';

	/**
	 * Enqueue both files with a version that changes with their contents.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		$css = SAKURA_TOOLS_PATH . 'assets/frontend/lottery.css';
		$js  = SAKURA_TOOLS_PATH . 'assets/frontend/lottery.js';

		wp_enqueue_style(
			self::STYLE,
			SAKURA_TOOLS_URL . 'assets/frontend/lottery.css',
			array(),
			self::version( $css )
		);

		wp_enqueue_script(
			self::SCRIPT,
			SAKURA_TOOLS_URL . 'assets/frontend/lottery.js',
			array(),
			self::version( $js ),
			true
		);
	}

	/**
	 * Enqueue the user-center tab stack.
	 *
	 * Intentionally separate from the front-page bundle: this tab is rendered by
	 * PHP and only needs its small pagination/copy/claim helper, not the games.
	 *
	 * @return void
	 */
	public static function enqueue_center(): void {
		$css = SAKURA_TOOLS_PATH . 'assets/frontend/lottery-center.css';
		$js  = SAKURA_TOOLS_PATH . 'assets/frontend/lottery-center.js';

		wp_enqueue_style(
			self::CENTER_STYLE,
			SAKURA_TOOLS_URL . 'assets/frontend/lottery-center.css',
			array(),
			self::version( $css )
		);

		wp_enqueue_script(
			self::CENTER_SCRIPT,
			SAKURA_TOOLS_URL . 'assets/frontend/lottery-center.js',
			array(),
			self::version( $js ),
			true
		);
	}

	/**
	 * Version string: plugin version + mtime + size.
	 *
	 * @param string $file Absolute path.
	 * @return string
	 */
	private static function version( string $file ): string {
		$mtime = is_readable( $file ) ? (int) filemtime( $file ) : 0;
		$size  = is_readable( $file ) ? (int) filesize( $file ) : 0;

		return ( defined( 'SAKURA_TOOLS_VERSION' ) ? (string) SAKURA_TOOLS_VERSION : '0' ) . '.' . $mtime . '.' . $size;
	}
}
