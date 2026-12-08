<?php
/**
 * Shell for /lucky.
 *
 * Prints no business markup: one skeleton node plus the bootstrap JSON. The
 * React island in assets/frontend/lottery.js renders every section from the
 * payload, so the first paint and GET /lottery/page always share one shape.
 *
 * @package Sakura\ImageOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$state = \Sakura\ImageOptimizer\Zibll\Lottery\Frontend\State::from_globals();

if ( ! $state ) {
	status_header( 503 );

	$page_title       = esc_html__( '抽奖中心', 'sakura-imgopt' );
	$fallback_message = esc_html__( '抽奖中心暂时无法加载，请稍后刷新重试。', 'sakura-imgopt' );

	echo '<!DOCTYPE html><html lang="zh-Hans"><head><meta charset="utf-8"><title>' . $page_title . '</title></head><body>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	echo '<p style="font-family:sans-serif;padding:40px;">' . $fallback_message . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	echo '</body></html>';

	return;
}

$payload = $state->build();
$flags   = wp_json_encode(
	$payload,
	JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);

// Keep the theme header and footer, but mark the body so the theme's
// multi-function header slider (hero/search/cards) can be hidden.
add_filter(
	'body_class',
	static function ( array $classes ): array {
		$classes[] = 'sakura-lottery-page-body';

		return $classes;
	}
);
get_header();
?>
<main id="sakura-lottery-page" class="container sakura-lottery-page" style="--sakura-lottery-page-width: <?php echo (int) $payload['page']['width']; ?>px" data-preview="<?php echo $payload['preview'] ? '1' : '0'; ?>" data-activity-open="<?php echo $payload['activity']['open'] ? '1' : '0'; ?>">
	<div id="sakura-lottery-root">
		<div class="sakura-lottery-boot" role="status" aria-live="polite">
			<span class="sakura-lottery-boot__dot" aria-hidden="true"></span>
			<p>正在加载幸运游乐场…</p>
		</div>
	</div>
</main>
<script type="application/json" id="sakura-lottery-bootstrap"><?php echo $flags; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON encoded with JSON_HEX_* flags. ?></script>
<noscript><p class="sakura-lottery-noscript">抽奖中心需要启用 JavaScript。</p></noscript>
<?php get_footer(); ?>
