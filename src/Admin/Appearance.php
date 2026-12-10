<?php
/**
 * Admin appearance settings.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Admin;

/**
 * Stores the shared page and card appearance used by every plugin screen.
 */
final class Appearance {

	public const OPTION = 'sakura_imgopt_ui_style';

	public const DEFAULT_WIDTH = 1480;
	public const MIN_WIDTH     = 960;
	public const MAX_WIDTH     = 1920;
	public const MAX_BORDER    = 6;
	public const MAX_RADIUS    = 40;

	/**
	 * Only the knobs the operator still owns.
	 *
	 * V2 moved the canvas and the card surface into design tokens: a hand-picked
	 * page colour fights the layered mist gradient, and a custom card colour
	 * breaks the paper metaphor every other page is built on. The keys are gone
	 * from the option too, so an old saved value can no longer reintroduce them.
	 */
	public const DEFAULTS = array(
		'page_width'   => self::DEFAULT_WIDTH,
		'border_width' => 1,
		// 2026-12-10：这个默认值必须与 tokens.css 的 --g-radius-card 完全一致。
		// 令牌在 2026-11-20 改成 22px 时这里没跟着改，于是「圆角 = 18」被当成默认值
		// 跳过、实际渲染 22px —— 0–40 里唯一一个填了也没用的值。
		'radius'       => 22,
		'shadow'       => 'default',
	);

	/**
	 * Current values, always normalized.
	 *
	 * @return array<string, int|string>
	 */
	public static function get(): array {
		$saved = get_option( self::OPTION, self::DEFAULTS );

		return self::sanitize( is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Sanitize the appearance option.
	 *
	 * @param mixed $value Raw option value.
	 * @return array<string, int|string>
	 */
	public static function sanitize( $value ): array {
		$value = is_array( $value ) ? $value : array();

		return array(
			'page_width'   => self::clamp_int( $value['page_width'] ?? self::DEFAULT_WIDTH, self::MIN_WIDTH, self::MAX_WIDTH, self::DEFAULT_WIDTH ),
			'border_width' => self::clamp_int( $value['border_width'] ?? self::DEFAULTS['border_width'], 0, self::MAX_BORDER, (int) self::DEFAULTS['border_width'] ),
			'radius'       => self::clamp_int( $value['radius'] ?? self::DEFAULTS['radius'], 0, self::MAX_RADIUS, (int) self::DEFAULTS['radius'] ),
			'shadow'       => in_array( $value['shadow'] ?? '', array( 'none', 'soft', 'strong' ), true ) ? (string) $value['shadow'] : 'default',
		);
	}

	/**
	 * Inline CSS variables for the page root. Defaults are omitted so the
	 * stylesheet tokens stay in charge until the user changes something.
	 */
	public static function inline_style(): string {
		$values = self::get();
		$style  = array();

		if ( self::DEFAULT_WIDTH !== $values['page_width'] ) {
			$style[] = '--g-page-max:' . $values['page_width'] . 'px';
		}

		/*
		 * 比较对象必须是 self::DEFAULTS，不能写死数字：这里曾写死 1 / 18，
		 * 令牌改成 22 后「等于默认值就不输出」的判断永远命中旧值，圆角 18 于是
		 * 成了唯一一个填了也没用的值（2026-12-10）。
		 */
		if ( (int) self::DEFAULTS['border_width'] !== $values['border_width'] ) {
			$style[] = '--g-card-border-width:' . $values['border_width'] . 'px';
		}

		if ( (int) self::DEFAULTS['radius'] !== $values['radius'] ) {
			$style[] = '--g-radius-card:' . $values['radius'] . 'px';
		}

		switch ( $values['shadow'] ) {
			case 'none':
				$style[] = '--g-shadow-card:none';
				break;
			case 'soft':
				$style[] = '--g-shadow-card:var(--g-shadow-soft)';
				break;
			case 'strong':
				$style[] = '--g-shadow-card:var(--g-shadow-pop)';
				break;
		}

		return implode( ';', $style );
	}

	/**
	 * @param mixed $value Raw number.
	 */
	private static function clamp_int( $value, int $min, int $max, int $fallback ): int {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}

		return max( $min, min( $max, (int) $value ) );
	}
}
