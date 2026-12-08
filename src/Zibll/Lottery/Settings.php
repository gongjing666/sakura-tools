<?php
/**
 * Lottery settings repository: one option array, 47 documented keys.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery;

/**
 * Reads, sanitizes and persists the lottery option.
 *
 * Defaults follow the migration decision of 2026-12-01: the activity starts
 * closed and both daily budgets are 0 (fail closed), even though the legacy
 * plugin shipped 20000/300.
 */
final class Settings {

	/**
	 * Option name; the array holds all 47 keys.
	 */
	public const OPTION = 'sakura_imgopt_zibll_lottery';

	/**
	 * Single activity-window key: array{start:string,end:string}, "" = open ended.
	 */
	public const WINDOW_KEY = 'lottery_window';

	/**
	 * Documented defaults for all 47 keys.
	 */
	public const DEFAULTS = array(
		'lottery_enabled'               => 0,
		'lottery_wheel_enabled'         => 1,
		'lottery_scratch_enabled'       => 1,
		'lottery_dice_enabled'          => 1,
		'lottery_window'                => array(
			'start' => '',
			'end'   => '',
		),
		'lottery_daily_free_times'      => 1,
		'lottery_cost_type'             => 'points',
		'lottery_wheel_cost'            => 10,
		'lottery_scratch_cost'          => 10,
		'lottery_dice_cost'             => 10,
		'lottery_user_win_limit'        => 0,
		'lottery_allow_repeat'          => 1,
		'lottery_animation_enabled'     => 1,
		'lottery_respect_reduced_motion' => 1,
		'lottery_show_skip_animation'   => 1,
		'lottery_blur_animation_behavior' => 'speedup',
		'lottery_animation_fallback_timeout' => 1200,
		'lottery_wheel_animation_style' => 'classic',
		'lottery_wheel_animation_duration' => 4600,
		'lottery_wheel_rotations'       => 7,
		'lottery_wheel_bounce'          => 0,
		'lottery_scratch_animation_style' => 'manual_fade',
		'lottery_scratch_animation_duration' => 360,
		'lottery_scratch_auto_reveal_time' => 15000,
		'lottery_scratch_reveal_percent' => 80,
		'lottery_scratch_direct_reveal' => 1,
		'lottery_dice_jump_style'       => 'light',
		'lottery_dice_roll_duration'    => 900,
		'lottery_dice_step_duration'    => 260,
		'lottery_dice_min_step_duration' => 90,
		'lottery_dice_max_move_duration' => 3500,
		'lottery_dice_compress_after'   => 20,
		'lottery_limit_user_2s'         => 1,
		'lottery_limit_user_minute'     => 30,
		'lottery_limit_ip_minute'       => 120,
		'lottery_limit_campaign_second' => 40,
		'lottery_limit_global_second'   => 60,
		'lottery_limit_concurrency'     => 20,
		'lottery_budget_daily_points'   => 0,
		'lottery_budget_daily_balance'  => 0,
		'lottery_budget_shards'         => 8,
		'lottery_budget_lock_wait_ms'   => 200,
		'lottery_budget_busy_retry_ms'  => 50,
		'lottery_draw_retry_attempts'   => 3,
		'lottery_draw_retry_backoff_ms' => 70,
		'lottery_notice'                => '',
		'lottery_rules'                 => '',
	);

	/**
	 * Card → owned keys. REST saves are filtered through this map.
	 */
	public const CARDS = array(
		'campaign'  => array(
			'lottery_enabled',
			'lottery_wheel_enabled',
			'lottery_scratch_enabled',
			'lottery_dice_enabled',
			'lottery_window',
			'lottery_daily_free_times',
			'lottery_cost_type',
			'lottery_wheel_cost',
			'lottery_scratch_cost',
			'lottery_dice_cost',
			'lottery_user_win_limit',
			'lottery_allow_repeat',
		),
		'budget'    => array(
			'lottery_budget_shards',
			'lottery_budget_lock_wait_ms',
			'lottery_budget_busy_retry_ms',
			'lottery_draw_retry_attempts',
			'lottery_draw_retry_backoff_ms',
		),
		'risk'      => array(
			'lottery_limit_user_2s',
			'lottery_limit_user_minute',
			'lottery_limit_ip_minute',
			'lottery_limit_campaign_second',
			'lottery_limit_global_second',
			'lottery_limit_concurrency',
			'lottery_budget_daily_points',
			'lottery_budget_daily_balance',
		),
		'animation' => array(
			'lottery_animation_enabled',
			'lottery_respect_reduced_motion',
			'lottery_show_skip_animation',
			'lottery_blur_animation_behavior',
			'lottery_animation_fallback_timeout',
			'lottery_wheel_animation_style',
			'lottery_wheel_animation_duration',
			'lottery_wheel_rotations',
			'lottery_wheel_bounce',
			'lottery_scratch_animation_style',
			'lottery_scratch_animation_duration',
			'lottery_scratch_auto_reveal_time',
			'lottery_scratch_reveal_percent',
			'lottery_scratch_direct_reveal',
			'lottery_dice_jump_style',
			'lottery_dice_roll_duration',
			'lottery_dice_step_duration',
			'lottery_dice_min_step_duration',
			'lottery_dice_max_move_duration',
			'lottery_dice_compress_after',
		),
		'copy'      => array(
			'lottery_notice',
			'lottery_rules',
		),
	);

	/**
	 * Switcher keys normalized to 0/1.
	 */
	private const BOOLEANS = array(
		'lottery_enabled',
		'lottery_wheel_enabled',
		'lottery_scratch_enabled',
		'lottery_dice_enabled',
		'lottery_allow_repeat',
		'lottery_animation_enabled',
		'lottery_respect_reduced_motion',
		'lottery_show_skip_animation',
		'lottery_wheel_bounce',
		'lottery_scratch_direct_reveal',
	);

	/**
	 * Integer ranges: min, max.
	 */
	private const INT_RANGES = array(
		'lottery_daily_free_times'           => array( 0, 100 ),
		'lottery_user_win_limit'             => array( 0, 100000 ),
		'lottery_animation_fallback_timeout' => array( 200, 5000 ),
		'lottery_wheel_animation_duration'   => array( 500, 10000 ),
		'lottery_wheel_rotations'            => array( 3, 12 ),
		'lottery_scratch_animation_duration' => array( 100, 3000 ),
		'lottery_scratch_auto_reveal_time'   => array( 0, 60000 ),
		'lottery_scratch_reveal_percent'     => array( 10, 90 ),
		'lottery_dice_roll_duration'         => array( 300, 3000 ),
		'lottery_dice_step_duration'         => array( 80, 800 ),
		'lottery_dice_min_step_duration'     => array( 80, 800 ),
		'lottery_dice_max_move_duration'     => array( 1000, 8000 ),
		'lottery_dice_compress_after'        => array( 8, 100 ),
		'lottery_limit_user_2s'              => array( 1, 5 ),
		'lottery_limit_user_minute'          => array( 1, 300 ),
		'lottery_limit_ip_minute'            => array( 1, 3000 ),
		'lottery_limit_campaign_second'      => array( 1, 1000 ),
		'lottery_limit_global_second'        => array( 1, 2000 ),
		'lottery_limit_concurrency'          => array( 1, 500 ),
		'lottery_budget_shards'              => array( 1, 32 ),
		'lottery_budget_lock_wait_ms'        => array( 0, 3000 ),
		'lottery_budget_busy_retry_ms'       => array( 10, 5000 ),
		'lottery_draw_retry_attempts'        => array( 1, 5 ),
		'lottery_draw_retry_backoff_ms'      => array( 0, 2000 ),
	);

	/**
	 * Decimal ranges: min, max.
	 */
	private const FLOAT_RANGES = array(
		'lottery_wheel_cost'           => array( 0, 100000000 ),
		'lottery_scratch_cost'         => array( 0, 100000000 ),
		'lottery_dice_cost'            => array( 0, 100000000 ),
		'lottery_budget_daily_points'  => array( 0, 100000000 ),
		'lottery_budget_daily_balance' => array( 0, 100000000 ),
	);

	/**
	 * Enum keys and their allowed values.
	 */
	private const ENUMS = array(
		'lottery_cost_type'             => array( 'points', 'balance', 'none' ),
		'lottery_blur_animation_behavior' => array( 'continue', 'speedup', 'finish' ),
		'lottery_wheel_animation_style' => array( 'classic', 'fast_slow', 'bounce', 'simple', 'none' ),
		'lottery_scratch_animation_style' => array( 'manual', 'manual_fade', 'auto_horizontal', 'auto_center', 'none' ),
		'lottery_dice_jump_style'       => array( 'light', 'bounce', 'fast', 'none' ),
	);

	/**
	 * Per-request cache of the sanitized option.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $cache = null;

	/**
	 * Read the full option, merged over defaults.
	 *
	 * @return array<string,mixed>
	 */
	public function all(): array {
		if ( null !== $this->cache ) {
			return $this->cache;
		}

		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$this->cache = self::sanitize( array_merge( self::DEFAULTS, $stored ) );

		return $this->cache;
	}

	/**
	 * One setting value.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Fallback when the key is unknown.
	 * @return mixed
	 */
	public function get( string $key, $fallback = null ) {
		$all = $this->all();

		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Boolean view of one setting.
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	public function bool( string $key ): bool {
		return (bool) $this->get( $key, false );
	}

	/**
	 * Integer view of one setting.
	 *
	 * @param string $key Setting key.
	 * @return int
	 */
	public function int( string $key ): int {
		return (int) $this->get( $key, 0 );
	}

	/**
	 * Float view of one setting.
	 *
	 * @param string $key Setting key.
	 * @return float
	 */
	public function float( string $key ): float {
		return (float) $this->get( $key, 0 );
	}

	/**
	 * String view of one setting.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	public function string( string $key ): string {
		return (string) $this->get( $key, '' );
	}

	/**
	 * Activity window as two timestamps; an empty side means "no bound".
	 *
	 * Stored as one parameter so the admin form, the REST save and the
	 * activity gate all read the same value: the two halves can never drift
	 * apart into "start set, end set from another save".
	 *
	 * @return array{start:string,end:string}
	 */
	public function window(): array {
		$value = $this->get( self::WINDOW_KEY, array() );

		if ( ! is_array( $value ) ) {
			return array( 'start' => '', 'end' => '' );
		}

		return array(
			'start' => (string) ( $value['start'] ?? '' ),
			'end'   => (string) ( $value['end'] ?? '' ),
		);
	}

	/**
	 * Merge a partial update, sanitize the whole array and persist it.
	 *
	 * @param array<string,mixed> $patch Changed keys.
	 * @return array<string,mixed> Sanitized option after save.
	 */
	public function save( array $patch ): array {
		if ( isset( $patch[ self::WINDOW_KEY ] ) ) {
			$window = self::window_sides( $patch[ self::WINDOW_KEY ] );

			if ( '' !== $window['start'] && '' !== $window['end'] && strtotime( $window['end'] ) <= strtotime( $window['start'] ) ) {
				// Keep the previous window instead of storing a reversed range.
				unset( $patch[ self::WINDOW_KEY ] );
			} else {
				$patch[ self::WINDOW_KEY ] = $window;
			}
		}

		$merged      = array_merge( $this->all(), $patch );
		$clean       = self::sanitize( $merged );
		update_option( self::OPTION, $clean, false );
		$this->cache = $clean;

		return $clean;
	}

	/**
	 * Save one admin card after dropping keys the card does not own.
	 *
	 * @param string              $card   campaign|risk|animation|copy.
	 * @param array<string,mixed> $fields Raw fields.
	 * @return array<string,mixed> Clean settings.
	 * @throws \InvalidArgumentException When the card is unknown.
	 */
	public function save_card( string $card, array $fields ): array {
		if ( ! isset( self::CARDS[ $card ] ) ) {
			throw new \InvalidArgumentException( 'Unknown lottery settings card.' );
		}

		$allowed = array_flip( self::CARDS[ $card ] );
		$patch   = array_intersect_key( $fields, $allowed );

		return $this->save( $patch );
	}

	/**
	 * Normalize a full option array against defaults, ranges and cross rules.
	 *
	 * @param array<string,mixed> $input Raw settings.
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $input ): array {
		$out = array();

		foreach ( self::DEFAULTS as $key => $default ) {
			$value = array_key_exists( $key, $input ) ? $input[ $key ] : $default;

			if ( in_array( $key, self::BOOLEANS, true ) ) {
				$out[ $key ] = ! empty( $value ) ? 1 : 0;
				continue;
			}
			if ( isset( self::INT_RANGES[ $key ] ) ) {
				$out[ $key ] = self::clamp_int( $value, self::INT_RANGES[ $key ][0], self::INT_RANGES[ $key ][1] );
				continue;
			}
			if ( isset( self::FLOAT_RANGES[ $key ] ) ) {
				$out[ $key ] = self::clamp_float( $value, self::FLOAT_RANGES[ $key ][0], self::FLOAT_RANGES[ $key ][1] );
				continue;
			}
			if ( isset( self::ENUMS[ $key ] ) ) {
				$out[ $key ] = in_array( (string) $value, self::ENUMS[ $key ], true ) ? (string) $value : $default;
				continue;
			}
				if ( self::WINDOW_KEY === $key ) {
					$out[ $key ] = self::window_value( $value );
					continue;
				}
			if ( 'lottery_notice' === $key ) {
				$out[ $key ] = self::textarea( (string) $value );
				continue;
			}
			if ( 'lottery_rules' === $key ) {
				$out[ $key ] = function_exists( 'wp_kses_post' ) ? wp_kses_post( (string) $value ) : (string) $value;
				continue;
			}

			$out[ $key ] = (string) $value;
		}

		// Cross rules.
		if ( 'points' === $out['lottery_cost_type'] ) {
			$out['lottery_wheel_cost']   = (int) $out['lottery_wheel_cost'];
			$out['lottery_scratch_cost'] = (int) $out['lottery_scratch_cost'];
			$out['lottery_dice_cost']    = (int) $out['lottery_dice_cost'];
		}

		if ( 1 === $out['lottery_enabled'] && 0 === $out['lottery_wheel_enabled'] && 0 === $out['lottery_scratch_enabled'] && 0 === $out['lottery_dice_enabled'] ) {
			$out['lottery_enabled'] = 0;
		}

		if ( $out['lottery_dice_min_step_duration'] > $out['lottery_dice_step_duration'] ) {
			$out['lottery_dice_min_step_duration'] = $out['lottery_dice_step_duration'];
		}

		return $out;
	}

	/**
	 * Clamp an integer value.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $min   Lower bound.
	 * @param int   $max   Upper bound.
	 * @return int
	 */
	private static function clamp_int( $value, int $min, int $max ): int {
		return max( $min, min( $max, (int) $value ) );
	}

	/**
	 * Clamp a decimal value to two places.
	 *
	 * @param mixed $value Raw value.
	 * @param float $min   Lower bound.
	 * @param float $max   Upper bound.
	 * @return float
	 */
	private static function clamp_float( $value, float $min, float $max ): float {
		return round( max( $min, min( $max, (float) $value ) ), 2 );
	}

	/**
	 * Accept YYYY-MM-DD HH:MM only; anything else becomes empty.
	 *
	 * @param string $value Raw datetime.
	 * @return string
	 */
	private static function datetime( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value ) ) {
			return '';
		}

		return false !== strtotime( $value ) ? $value : '';
	}

	/**
	 * Normalize one stored window value.
	 *
	 * Accepts the array shape only; a legacy scalar or a reversed range is
	 * reduced to what the activity gate can actually honour (an end that is
	 * not after the start is dropped, leaving the start open ended).
	 *
	 * @param mixed $value Raw window.
	 * @return array{start:string,end:string}
	 */
	private static function window_value( $value ): array {
		$window = self::window_sides( $value );

		if ( '' !== $window['start'] && '' !== $window['end'] && strtotime( $window['end'] ) <= strtotime( $window['start'] ) ) {
			$window['end'] = '';
		}

		return $window;
	}

	/**
	 * Normalize both sides without deciding what a reversed range means.
	 *
	 * save() needs the raw pair to tell "reversed" (keep the previous window)
	 * from "open ended" (write it); sanitize() then reduces a reversed range
	 * that reached it from somewhere else.
	 *
	 * @param mixed $value Raw window.
	 * @return array{start:string,end:string}
	 */
	private static function window_sides( $value ): array {
		if ( ! is_array( $value ) ) {
			return array( 'start' => '', 'end' => '' );
		}

		return array(
			'start' => self::datetime( (string) ( $value['start'] ?? '' ) ),
			'end'   => self::datetime( (string) ( $value['end'] ?? '' ) ),
		);
	}

	/**
	 * Sanitize a multiline textarea.
	 *
	 * @param string $value Raw text.
	 * @return string
	 */
	private static function textarea( string $value ): string {
		if ( function_exists( 'sanitize_textarea_field' ) ) {
			return sanitize_textarea_field( $value );
		}

		return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $value ) : $value;
	}
}
