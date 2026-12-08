<?php
/**
 * zibll site-message adapter.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

/**
 * Pushes one notification into the theme's message table.
 *
 * The lottery keeps its own records, but the winner still reads notifications in
 * 子比主题 → 消息通知. ZibMsg is the theme's own writer (system category), so the
 * message shows up in the same place as every other site notice. The class only
 * exists when the theme is active, which is why the call is guarded: on a bare
 * WordPress install the lottery must keep working without notifications.
 */
final class Theme_Message {

	/**
	 * Send one site message to a user.
	 *
	 * @param int    $user_id Receiver.
	 * @param string $title   Subject line.
	 * @param string $content HTML body (the theme stores it as-is).
	 * @param string $type    Message category; `system` is the theme's 系统通知.
	 * @return bool True when the theme accepted the row.
	 */
	public static function send( int $user_id, string $title, string $content, string $type = 'system' ): bool {
		if ( $user_id < 1 || '' === $title || ! class_exists( '\ZibMsg' ) ) {
			return false;
		}

		// The theme composes front-end copy, so switch languages while writing.
		if ( function_exists( 'zib_switch_to_frontend_locale' ) ) {
			zib_switch_to_frontend_locale();
		}

		$result = call_user_func(
			array( '\ZibMsg', 'add' ),
			array(
				'send_user'    => 'admin',
				'receive_user' => $user_id,
				'type'         => $type,
				'title'        => wp_strip_all_tags( $title ),
				'content'      => $content,
			)
		);

		if ( function_exists( 'zib_restore_previous_locale' ) ) {
			zib_restore_previous_locale();
		}

		return false !== $result;
	}
}
