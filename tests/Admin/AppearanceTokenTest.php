<?php
/**
 * 外观默认值必须与令牌逐项相等（03 §14.3 / §10.2）。
 *
 * `Appearance::inline_style()` 用「值等于默认值就不输出」来保证令牌表是唯一来源：
 * 默认时不写行内变量，页面就用 `tokens.css` 里的值。这条约定只有在
 * 「PHP 里的默认值 == 令牌里的值」时才成立；两边一旦漂移，那个取值就会变成
 * 「填了也没用」—— 2026-12-10 就栽过：令牌在 2026-11-20 把 --g-radius-card 改成
 * 22px，Appearance::DEFAULTS 仍写 18，于是圆角填 18 会被当作默认跳过、实际渲染
 * 22px，是 0–40 里唯一一个改不动的值。
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Admin\Appearance;
use Sakura\ImageOptimizer\Admin\Layout;

require_once dirname( __DIR__, 2 ) . '/src/Admin/Appearance.php';
require_once dirname( __DIR__, 2 ) . '/src/Admin/Layout.php';

final class AppearanceTokenTest extends TestCase {

	/**
	 * `tokens.css` 里某个自定义属性的 px 值。
	 *
	 * @param string $css  Stylesheet contents.
	 * @param string $name Custom property name, including the leading `--`.
	 * @return int
	 */
	private static function px( string $css, string $name ): int {
		$pattern = '/' . preg_quote( $name, '/' ) . ':\s*(\d+)px\s*;/';
		self::assertSame( 1, preg_match( $pattern, $css, $m ), $name . ' is missing from tokens.css' );

		return (int) $m[1];
	}

	/**
	 * 外观默认值与令牌一一对应。
	 *
	 * @return void
	 */
	public function test_appearance_defaults_match_the_tokens(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/ui/tokens.css' );

		self::assertSame( self::px( $css, '--g-page-max' ), Appearance::DEFAULTS['page_width'], 'page_width' );
		self::assertSame( self::px( $css, '--g-card-border-width' ), Appearance::DEFAULTS['border_width'], 'border_width' );
		self::assertSame( self::px( $css, '--g-radius-card' ), Appearance::DEFAULTS['radius'], 'radius' );
		self::assertSame( self::px( $css, '--g-grid-gap-x' ), Layout::DEFAULT_GAPS['gapX'], 'gapX' );
		self::assertSame( self::px( $css, '--g-grid-gap-y' ), Layout::DEFAULT_GAPS['gapY'], 'gapY' );
	}

	/**
	 * 客户端那份默认值（boot.js 的 DEFAULTS）也要与 PHP 相等。
	 *
	 * applyCanvas() 用「等于默认值就 removeProperty」写行内变量，两边不一致时
	 * 保存当场不生效 —— 只有刷新才看到，看起来就是「设置失效」。
	 *
	 * @return void
	 */
	public function test_client_defaults_match_the_php_defaults(): void {
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/ui/src/system/boot.js' );

		foreach ( array( 'page_width', 'border_width', 'radius', 'gapX', 'gapY' ) as $key ) {
			self::assertSame(
				1,
				preg_match( '/\b' . $key . ':\s*(\d+)/', $js, $m ),
				'boot.js DEFAULTS misses ' . $key
			);
			$expected = 'gapX' === $key || 'gapY' === $key
				? (int) Layout::DEFAULT_GAPS[ $key ]
				: (int) Appearance::DEFAULTS[ $key ];
			self::assertSame( $expected, (int) $m[1], 'boot.js ' . $key );
		}

		self::assertSame( 1, preg_match( "/\bshadow:\s*'([a-z]+)'/", $js, $m ), 'boot.js DEFAULTS misses shadow' );
		self::assertSame( (string) Appearance::DEFAULTS['shadow'], (string) $m[1], 'boot.js shadow' );
	}

	/**
	 * 除默认值外的每个取值都必须写进行内变量 —— 不存在「填了也没用」的值。
	 *
	 * 这条直接对应 2026-12-10 的事故：圆角 18 被当成默认值跳过，用户在界面上
	 * 改成 18 之后页面毫无变化。任何一项只要「不等于默认却没输出」，测试就红。
	 *
	 * @return void
	 */
	public function test_every_non_default_value_is_emitted(): void {
		$cases = array(
			'page_width'   => array( Appearance::MIN_WIDTH, 1600, Appearance::MAX_WIDTH ),
			'border_width' => array( 0, 3, Appearance::MAX_BORDER ),
			'radius'       => array( 0, 18, 30, Appearance::MAX_RADIUS ),
		);

		foreach ( $cases as $key => $values ) {
			foreach ( $values as $value ) {
				$GLOBALS['sakura_test_options'] = array();

				$state = Appearance::DEFAULTS;
				$state[ $key ] = $value;

				update_option( Appearance::OPTION, $state );

				$style = Appearance::inline_style();

				if ( (int) Appearance::DEFAULTS[ $key ] === (int) $value ) {
					self::assertSame( '', $style, $key . ' = default should stay on the token' );
					continue;
				}

				self::assertStringContainsString(
					(string) $value,
					$style,
					$key . ' = ' . $value . ' was silently dropped'
				);
			}
		}

		unset( $GLOBALS['sakura_test_options'] );
	}

	/**
	 * 阴影的 default 档就是令牌里的那一层，不需要行内覆盖。
	 *
	 * @return void
	 */
	public function test_default_shadow_is_declared_as_a_token(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/ui/tokens.css' );

		self::assertSame( 'default', Appearance::DEFAULTS['shadow'] );
		self::assertSame( 1, preg_match( '/--g-shadow-card:\s*\S/', $css ), 'tokens.css must declare --g-shadow-card' );
	}
}
