<?php
/**
 * Visitor-facing labels shared by the lottery page and the user-center tab.
 *
 * One source for game names, prize-type names, award statuses and the amount
 * strings derived from a stored request row. Keeping them here means the two
 * front surfaces cannot describe the same row differently.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Frontend;

/**
 * Pure label helpers.
 */
final class Labels {

	/**
	 * Game icons.
	 *
	 * @var array<string,string>
	 */
	public const GAMES = array(
		'wheel'   => 'fa-refresh',
		'scratch' => 'fa-ticket',
		'dice'    => 'fa-cube',
	);

	/**
	 * Icon used for each prize type.
	 *
	 * @var array<string,string>
	 */
	public const TYPE_ICONS = array(
		'none'          => 'fa-meh-o',
		'points'        => 'fa-star',
		'balance'       => 'fa-money',
		'zib_card_pass' => 'fa-credit-card',
		'coupon'        => 'fa-ticket',
		'physical'      => 'fa-gift',
		'virtual'       => 'fa-cloud',
	);

	/**
	 * Public game label.
	 *
	 * @param string $game Game key.
	 * @return string
	 */
	public static function game_label( string $game ): string {
		switch ( sanitize_key( $game ) ) {
			case 'wheel':
				return __( '幸运转盘', 'sakura-imgopt' );
			case 'scratch':
				return __( '刮刮乐', 'sakura-imgopt' );
			case 'dice':
				return __( '大富翁骰子', 'sakura-imgopt' );
		}

		return __( '小游戏', 'sakura-imgopt' );
	}

	/**
	 * Icon class for one game.
	 *
	 * @param string $game Game key.
	 * @return string
	 */
	public static function game_icon( string $game ): string {
		$game = sanitize_key( $game );

		return (string) ( self::GAMES[ $game ] ?? 'fa-gamepad' );
	}

	/**
	 * Public prize-type label.
	 *
	 * @param string $type Prize type.
	 * @return string
	 */
	public static function prize_type_label( string $type ): string {
		switch ( sanitize_key( $type ) ) {
			case 'none':
				return __( '参与奖', 'sakura-imgopt' );
			case 'points':
				return __( '积分', 'sakura-imgopt' );
			case 'balance':
				return __( '余额', 'sakura-imgopt' );
			case 'zib_card_pass':
				return __( '卡密', 'sakura-imgopt' );
			case 'coupon':
				return __( '优惠券', 'sakura-imgopt' );
			case 'physical':
				return __( '实物奖品', 'sakura-imgopt' );
			case 'virtual':
				return __( '虚拟奖品', 'sakura-imgopt' );
		}

		return __( '活动奖品', 'sakura-imgopt' );
	}

	/**
	 * Icon class for one prize type.
	 *
	 * @param string $type Prize type.
	 * @return string
	 */
	public static function type_icon( string $type ): string {
		$type = sanitize_key( $type );

		return (string) ( self::TYPE_ICONS[ $type ] ?? 'fa-trophy' );
	}

	/**
	 * Headline shown for one row.
	 *
	 * Points and balance are described by their type because the amount is the
	 * important part; card, coupon, physical and virtual prizes keep the
	 * administrator's prize name.
	 *
	 * @param string $type Prize type.
	 * @param string $name Prize name.
	 * @return string
	 */
	public static function headline( string $type, string $name ): string {
		$type = sanitize_key( $type );
		$name = trim( $name );

		if ( 'points' === $type ) {
			return __( '积分奖励', 'sakura-imgopt' );
		}

		if ( 'balance' === $type ) {
			return __( '余额奖励', 'sakura-imgopt' );
		}

		if ( 'none' === $type ) {
			return __( '谢谢参与', 'sakura-imgopt' );
		}

		return '' !== $name ? $name : self::prize_type_label( $type );
	}

	/**
	 * Secondary name for points/balance rows (e.g. "新年红包").
	 *
	 * @param string $type Prize type.
	 * @param string $name Prize name.
	 * @return string
	 */
	public static function secondary( string $type, string $name ): string {
		$type = sanitize_key( $type );
		$name = trim( $name );

		if ( ! in_array( $type, array( 'points', 'balance' ), true ) || '' === $name ) {
			return '';
		}

		$label = self::prize_type_label( $type );

		if ( '' !== $label && false !== mb_strpos( $name, $label ) ) {
			return '';
		}

		if ( false !== mb_strpos( $name, __( '谢谢参与', 'sakura-imgopt' ) ) ) {
			return '';
		}

		return $name;
	}

	/**
	 * Amount string derived from the stored value.
	 *
	 * @param string $type  Prize type.
	 * @param float  $value Stored value.
	 * @return string
	 */
	public static function value_label( string $type, float $value ): string {
		$type = sanitize_key( $type );

		if ( $value <= 0 ) {
			return '';
		}

		if ( 'points' === $type ) {
			return '+' . number_format_i18n( (int) round( $value ) ) . ' ' . __( '积分', 'sakura-imgopt' );
		}

		if ( 'balance' === $type ) {
			return '¥' . number_format_i18n( $value, 2 );
		}

		return '';
	}

	/**
	 * Visitor-facing status for one request row.
	 *
	 * @param string $prize_type  Prize type.
	 * @param float  $prize_value Prize value.
	 * @param string $award_status Stored award status.
	 * @return string
	 */
	public static function status_label( string $prize_type, float $prize_value, string $award_status ): string {
		$type = sanitize_key( $prize_type );

		if ( 'none' === $type ) {
			return $prize_value > 0
				? __( '无需发放', 'sakura-imgopt' )
				: __( '未中奖', 'sakura-imgopt' );
		}

		$labels = array(
			'awarded'         => in_array( $type, array( 'points', 'balance' ), true )
				? __( '已到账', 'sakura-imgopt' )
				: __( '已发放', 'sakura-imgopt' ),
			'card_ready'      => __( '卡密已发放', 'sakura-imgopt' ),
			'coupon_pending'  => __( '待发放', 'sakura-imgopt' ),
			'coupon_ready'    => __( '已发放', 'sakura-imgopt' ),
			'pending_claim'   => __( '待领取', 'sakura-imgopt' ),
			'claim_submitted' => 'virtual' === $type ? __( '待发放', 'sakura-imgopt' ) : __( '待发货', 'sakura-imgopt' ),
			'shipped'         => __( '已发货', 'sakura-imgopt' ),
			'manual_pending'  => 'virtual' === $type ? __( '待领取', 'sakura-imgopt' ) : __( '待发放', 'sakura-imgopt' ),
			'fulfilled'       => __( '已完成', 'sakura-imgopt' ),
			'failed'          => __( '发放失败', 'sakura-imgopt' ),
			'cancelled'       => __( '已取消', 'sakura-imgopt' ),
			'processing'      => __( '处理中', 'sakura-imgopt' ),
		);

		return (string) ( $labels[ $award_status ] ?? __( '已记录', 'sakura-imgopt' ) );
	}

	/**
	 * Status pill tone for one row.
	 *
	 * @param string $prize_type   Prize type.
	 * @param string $award_status Stored award status.
	 * @return string success|warning|danger|neutral
	 */
	public static function status_tone( string $prize_type, string $award_status ): string {
		if ( 'none' === sanitize_key( $prize_type ) ) {
			return 'neutral';
		}

		if ( in_array( $award_status, array( 'awarded', 'card_ready', 'coupon_ready', 'shipped', 'fulfilled' ), true ) ) {
			return 'success';
		}

		if ( in_array( $award_status, array( 'pending_claim', 'claim_submitted', 'manual_pending', 'coupon_pending', 'processing' ), true ) ) {
			return 'warning';
		}

		if ( in_array( $award_status, array( 'failed', 'cancelled' ), true ) ) {
			return 'danger';
		}

		return 'neutral';
	}
}
