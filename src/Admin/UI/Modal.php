<?php
/**
 * Prompt modal: one centered dialog for save results, connection tests and
 * setup nudges.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Admin\UI;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the shared .sakura-modal markup.
 *
 * The dialog reports; it does not gate anything. A prompt that blocks work
 * until answered belongs to the screen that owns the lock (see
 * S3\Config_Notice). Everything here can be dismissed three ways — the X, the
 * acknowledge button, or Escape — and none of them write to the database.
 *
 * The node must be echoed inside the page root so the accent tokens reach it.
 * The card sits on a thin scrim while open (CSS owns it); the page underneath
 * stays scrollable — closing never moves the operator.
 */
final class Modal {

	/**
	 * Render one prompt.
	 *
	 * @param array<string,mixed> $args {
	 *     @type string $id          Element id. Generated when omitted.
	 *     @type string $tone        Deprecated: accepted for compatibility, no longer changes the artwork.
	 *     @type string $title       Heading. Required.
	 *     @type string $message     Body copy. May contain escaped HTML.
	 *     @type string $body        Extra markup under the copy.
	 *     @type string $size        Empty for the 560px card, "compact" for 440px.
	 *     @type string $button      Label of the acknowledge button.
	 *     @type string $variant     Button variant for the acknowledge control.
	 *     @type bool   $autoshow    Open on load. Default true.
	 *     @type string $return_to   CSS selector for the focus target on close.
	 *     @type string $class       Extra classes on the root.
	 * }
	 * @return void
	 */
	public static function render( array $args ): void {
		$title = isset( $args['title'] ) ? (string) $args['title'] : '';
		if ( '' === $title ) {
			return;
		}

		$id     = isset( $args['id'] ) ? sanitize_key( (string) $args['id'] ) : 'sakura-modal-' . substr( md5( $title ), 0, 8 );
		$text   = isset( $args['message'] ) ? (string) $args['message'] : '';
		$body   = isset( $args['body'] ) ? (string) $args['body'] : '';
		$size   = isset( $args['size'] ) && 'compact' === $args['size'] ? 'compact' : '';
		$class  = isset( $args['class'] ) ? (string) $args['class'] : '';
		$button = isset( $args['button'] ) && '' !== (string) $args['button'] ? (string) $args['button'] : __( '知道了', 'sakura-imgopt' );
		$variant = isset( $args['variant'] ) ? sanitize_key( (string) $args['variant'] ) : 'primary';
		if ( ! in_array( $variant, array( 'primary', 'ghost' ), true ) ) {
			$variant = 'primary';
		}
		$autoshow = ! isset( $args['autoshow'] ) || (bool) $args['autoshow'];

		$title_id = $id . '-title';
		$desc_id  = $id . '-desc';

		$classes = 'sakura-modal';
		if ( '' !== $class ) {
			$classes .= ' ' . $class;
		}

		echo '<div class="' . esc_attr( $classes ) . '" id="' . esc_attr( $id ) . '" hidden aria-hidden="true"';
		if ( $autoshow ) {
			echo ' data-sakura-modal-autoshow="1"';
		}
		// Where focus goes on close when the opener no longer exists (a page
		// reload moved it). Scoped to this page root by the caller's selector.
		if ( ! empty( $args['return_to'] ) ) {
			echo ' data-sakura-modal-return="' . esc_attr( (string) $args['return_to'] ) . '"';
		}
		echo '>';
		echo '<div class="sakura-modal__card" role="dialog" aria-labelledby="' . esc_attr( $title_id ) . '" aria-describedby="' . esc_attr( $desc_id ) . '"';
		if ( '' !== $size ) {
			echo ' data-modal-size="' . esc_attr( $size ) . '"';
		}
		echo ' tabindex="-1">';

		echo '<button type="button" class="sakura-modal__close" data-sakura-modal-close aria-label="' . esc_attr__( '关闭', 'sakura-imgopt' ) . '">';
		echo self::close_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG.
		echo '</button>';

		// 2026-12-08：鲸鱼与眉标从卡片上删除，头部只剩标题与说明；tone 仍不
		// 影响外观（保留参数是为了不动十几处调用点）。
		echo '<div class="sakura-modal__head">';

		echo '<h2 id="' . esc_attr( $title_id ) . '" tabindex="-1" data-sakura-modal-focus>' . esc_html( $title ) . '</h2>';

		if ( '' !== $text ) {
			echo '<p id="' . esc_attr( $desc_id ) . '">' . wp_kses_post( $text ) . '</p>';
		} else {
			echo '<p id="' . esc_attr( $desc_id ) . '" hidden></p>';
		}

		echo '</div>';

		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Caller passes escaped markup.

		echo '<div class="sakura-modal__actions" data-align="end">';
		echo '<button type="button" class="btn btn--' . esc_attr( $variant ) . '" data-sakura-modal-close>' . esc_html( $button ) . '</button>';
		echo '</div>';

		echo '</div></div>';
	}

	/**
	 * The close glyph in the corner.
	 *
	 * Public so the system payload can hand the same glyph to React; the two
	 * dialog implementations then never drift apart.
	 *
	 * @return string SVG markup.
	 */
	public static function close_icon(): string {
		return '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6 6 18"/></svg>';
	}

}
