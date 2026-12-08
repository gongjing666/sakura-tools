<?php
/**
 * Shell for /lucky and the lottery page template.
 *
 * Keeps the theme header and footer; the body class added by Frontend\Page
 * lets the stylesheet suppress the theme's multi-function header (hero, search
 * box and icon cards), which the theme prints from header.php for any page its
 * display rule matches.
 *
 * @package Sakura\ImageOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();

require __DIR__ . '/lottery-shell.php';

get_footer();
