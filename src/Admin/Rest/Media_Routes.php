<?php
/**
 * Registers the media picker routes on every request.
 *
 * @package Sakura_Image_Optimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Admin\Rest;

use Sakura\ImageOptimizer\Contracts\Module;
use Sakura\ImageOptimizer\Support\Boundary;
use Sakura\ImageOptimizer\Support\Hook_Loader;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only cabinet endpoints for the shared picker.
 */
final class Media_Routes implements Module {

	/**
	 * Register hooks.
	 *
	 * @param Hook_Loader $hooks Hook loader.
	 * @return void
	 */
	public function register_hooks( Hook_Loader $hooks ): void {
		$hooks->add_action( 'rest_api_init', Boundary::rest_registration( 'user-files/rest/register-media-routes', array( Media_Controller::class, 'register' ) ) );
	}
}
