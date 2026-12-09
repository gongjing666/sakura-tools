<?php
/**
 * Fake Zibll message store for NotifierSenderTest.
 *
 * @package Sakura_Image_Optimizer
 */

if ( ! class_exists( 'ZibMsg' ) ) {
	/**
	 * Captures the values handed to ZibMsg::add().
	 */
	final class ZibMsg {

		/**
		 * Last values.
		 *
		 * @var array<string, mixed>
		 */
		public static array $captured = array();

		/**
		 * Record one message and return a stable id.
		 *
		 * @param array<string, mixed> $values Message values.
		 * @return int
		 */
		public static function add( array $values ): int {
			self::$captured = $values;

			return 4242;
		}
	}
}
