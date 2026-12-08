<?php
/**
 * Lottery island shell.
 *
 * Prints no business markup: one skeleton node plus the bootstrap JSON. The
 * React island in assets/frontend/lottery.js renders every section from the
 * payload, so the first paint and GET /lottery/page always share one shape.
 *
 * Included by lottery-center.php (theme header/footer around it) and returned
 * by the [sakura_lottery] shortcode (inside page content).
 *
 * @package Sakura\ImageOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$state = \Sakura\ImageOptimizer\Zibll\Lottery\Frontend\State::from_globals();

if ( ! $state ) {
	if ( ! headers_sent() && function_exists( 'status_header' ) ) {
		status_header( 503 );
	}

	echo '<p class="sakura-lottery-unavailable">' . esc_html__( '抽奖中心暂时无法加载，请稍后刷新重试。', 'sakura-imgopt' ) . '</p>';

	return;
}

$payload = $state->build();
$flags   = wp_json_encode(
	$payload,
	JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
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
