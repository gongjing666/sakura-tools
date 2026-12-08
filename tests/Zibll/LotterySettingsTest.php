<?php
/**
 * Tests for the lottery settings repository.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Lifecycle;

/**
 * Covers defaults, clamping and cross rules.
 */
final class LotterySettingsTest extends TestCase {

	/**
	 * Fresh option store per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['sakura_test_options'] = array();
	}

	/**
	 * 47 documented keys, safe defaults: closed activity and zero budgets.
	 *
	 * @return void
	 */
	public function test_defaults_are_safe_and_complete(): void {
		$this->assertCount( 47, Settings::DEFAULTS );
		$this->assertSame( 0, Settings::DEFAULTS['lottery_enabled'] );
		$this->assertSame( 0, Settings::DEFAULTS['lottery_budget_daily_points'] );
		$this->assertSame( 0, Settings::DEFAULTS['lottery_budget_daily_balance'] );
		$this->assertSame( 'points', Settings::DEFAULTS['lottery_cost_type'] );
		$this->assertSame( 8, Settings::DEFAULTS['lottery_budget_shards'] );
		$this->assertSame( 200, Settings::DEFAULTS['lottery_budget_lock_wait_ms'] );
		$this->assertSame( 50, Settings::DEFAULTS['lottery_budget_busy_retry_ms'] );
		$this->assertSame( 3, Settings::DEFAULTS['lottery_draw_retry_attempts'] );
		$this->assertSame( 70, Settings::DEFAULTS['lottery_draw_retry_backoff_ms'] );
	}

	/**
	 * The budget tuning card owns only its five runtime keys.
	 *
	 * @return void
	 */
	public function test_budget_tuning_card_keeps_owned_keys(): void {
		$settings = new Settings();
		$out      = $settings->save_card(
			'budget',
			array(
				'lottery_budget_shards'         => 4,
				'lottery_budget_lock_wait_ms'   => 500,
				'lottery_budget_busy_retry_ms'  => 80,
				'lottery_draw_retry_attempts'   => 4,
				'lottery_draw_retry_backoff_ms' => 120,
				'lottery_budget_daily_points'   => 999,
			)
		);

		$this->assertSame( 4, $out['lottery_budget_shards'] );
		$this->assertSame( 500, $out['lottery_budget_lock_wait_ms'] );
		$this->assertSame( 80, $out['lottery_budget_busy_retry_ms'] );
		$this->assertSame( 4, $out['lottery_draw_retry_attempts'] );
		$this->assertSame( 120, $out['lottery_draw_retry_backoff_ms'] );
		$this->assertSame( 0.0, (float) $out['lottery_budget_daily_points'] );
	}

	/**
	 * A missing option reads as the full default array.
	 *
	 * @return void
	 */
	public function test_missing_option_reads_defaults(): void {
		$settings = new Settings();

		$this->assertCount( 47, $settings->all() );
		$this->assertFalse( $settings->bool( 'lottery_enabled' ) );
		$this->assertSame( 'points', $settings->string( 'lottery_cost_type' ) );
		$this->assertSame( 10, $settings->int( 'lottery_wheel_cost' ) );
	}

	/**
	 * Numbers and switches are clamped to their documented ranges.
	 *
	 * @return void
	 */
	public function test_numbers_and_switches_are_clamped(): void {
		$out = Settings::sanitize(
			array(
				'lottery_daily_free_times' => 999,
				'lottery_wheel_cost'       => -5,
				'lottery_limit_user_2s'    => 0,
				'lottery_wheel_rotations'  => 99,
				'lottery_enabled'          => 'yes',
			)
		);

		$this->assertSame( 100, $out['lottery_daily_free_times'] );
		$this->assertSame( 0, $out['lottery_wheel_cost'] );
		$this->assertSame( 1, $out['lottery_limit_user_2s'] );
		$this->assertSame( 12, $out['lottery_wheel_rotations'] );
		$this->assertSame( 1, $out['lottery_enabled'] );
	}

	/**
	 * Unknown cost types fall back to points.
	 *
	 * @return void
	 */
	public function test_cost_type_whitelist(): void {
		$out = Settings::sanitize( array( 'lottery_cost_type' => 'bitcoin' ) );

		$this->assertSame( 'points', $out['lottery_cost_type'] );
	}

	/**
	 * Turning every game off must also close the activity.
	 *
	 * @return void
	 */
	public function test_all_games_off_closes_activity(): void {
		$out = Settings::sanitize(
			array(
				'lottery_enabled'         => 1,
				'lottery_wheel_enabled'   => 0,
				'lottery_scratch_enabled' => 0,
				'lottery_dice_enabled'    => 0,
			)
		);

		$this->assertSame( 0, $out['lottery_enabled'] );
	}

	/**
	 * The activity window is one setting with two sides.
	 *
	 * @return void
	 */
	public function test_window_keeps_both_sides(): void {
		$out = Settings::sanitize(
			array(
				'lottery_window' => array(
					'start' => '2026-12-01 10:00',
					'end'   => '2026-12-31 23:59',
				),
			)
		);

		$this->assertSame(
			array( 'start' => '2026-12-01 10:00', 'end' => '2026-12-31 23:59' ),
			$out['lottery_window']
		);
	}

	/**
	 * One empty side means that side is unbounded.
	 *
	 * @return void
	 */
	public function test_window_allows_open_ended_sides(): void {
		$start = Settings::sanitize( array( 'lottery_window' => array( 'start' => '2026-12-01 10:00', 'end' => '' ) ) );
		$end   = Settings::sanitize( array( 'lottery_window' => array( 'start' => '', 'end' => '2026-12-31 23:59' ) ) );

		$this->assertSame( array( 'start' => '2026-12-01 10:00', 'end' => '' ), $start['lottery_window'] );
		$this->assertSame( array( 'start' => '', 'end' => '2026-12-31 23:59' ), $end['lottery_window'] );
	}

	/**
	 * A reversed range loses its end instead of inverting the window.
	 *
	 * @return void
	 */
	public function test_window_drops_end_before_start(): void {
		$out = Settings::sanitize(
			array(
				'lottery_window' => array(
					'start' => '2026-12-01 10:00',
					'end'   => '2026-12-01 09:00',
				),
			)
		);

		$this->assertSame( array( 'start' => '2026-12-01 10:00', 'end' => '' ), $out['lottery_window'] );
	}

	/**
	 * Saving a reversed range keeps the previous window.
	 *
	 * @return void
	 */
	public function test_save_keeps_previous_window_when_reversed(): void {
		$settings = new Settings();
		$settings->save(
			array(
				'lottery_window' => array(
					'start' => '2026-12-01 10:00',
					'end'   => '2026-12-31 23:59',
				),
			)
		);

		$saved = $settings->save(
			array(
				'lottery_window' => array(
					'start' => '2027-01-02 10:00',
					'end'   => '2027-01-01 10:00',
				),
			)
		);

		$this->assertSame(
			array( 'start' => '2026-12-01 10:00', 'end' => '2026-12-31 23:59' ),
			$saved['lottery_window']
		);
	}

	/**
	 * The upgrade routine folds the retired pair into one window and deletes it.
	 *
	 * @return void
	 */
	public function test_upgrade_folds_retired_keys_into_one_window(): void {
		update_option(
			Settings::OPTION,
			array_merge(
				Settings::DEFAULTS,
				array(
					'lottery_enabled'  => 1,
					'lottery_start_at' => '2026-12-01 10:00',
					'lottery_end_at'   => '2026-12-31 23:59',
				)
			),
			false
		);

		$this->assertTrue( Lifecycle::migrate_settings() );

		$stored = get_option( Settings::OPTION );
		$this->assertArrayNotHasKey( 'lottery_start_at', $stored );
		$this->assertArrayNotHasKey( 'lottery_end_at', $stored );
		$this->assertSame(
			array( 'start' => '2026-12-01 10:00', 'end' => '2026-12-31 23:59' ),
			$stored['lottery_window']
		);
		$this->assertSame( 1, $stored['lottery_enabled'] );
		$this->assertFalse( Lifecycle::migrate_settings(), 'a second run must not write again' );
	}

	/**
	 * A window saved after the upgrade is not blanked by the retired pair.
	 *
	 * @return void
	 */
	public function test_upgrade_keeps_the_newer_window_sides(): void {
		update_option(
			Settings::OPTION,
			array_merge(
				Settings::DEFAULTS,
				array(
					'lottery_start_at' => '2026-11-01 09:00',
					'lottery_end_at'   => '2026-11-30 09:00',
					'lottery_window'   => array( 'start' => '2026-11-15 10:00', 'end' => '' ),
				)
			),
			false
		);

		Lifecycle::migrate_settings();

		$stored = get_option( Settings::OPTION );
		$this->assertSame( array( 'start' => '2026-11-15 10:00', 'end' => '2026-11-30 09:00' ), $stored['lottery_window'] );
	}

	/**
	 * The dice per-step floor cannot exceed the step duration.
	 *
	 * @return void
	 */
	public function test_dice_min_step_is_capped_by_step(): void {
		$out = Settings::sanitize(
			array(
				'lottery_dice_step_duration'     => 200,
				'lottery_dice_min_step_duration' => 500,
			)
		);

		$this->assertSame( 200, $out['lottery_dice_min_step_duration'] );
	}

	/**
	 * Unknown keys are dropped, not persisted.
	 *
	 * @return void
	 */
	public function test_unknown_keys_are_dropped(): void {
		$out = Settings::sanitize( array( 'lottery_unknown_key' => 1 ) );

		$this->assertArrayNotHasKey( 'lottery_unknown_key', $out );
		$this->assertCount( 47, $out );
	}

	/**
	 * Saving merges the patch, sanitizes and persists it.
	 *
	 * @return void
	 */
	public function test_save_merges_and_persists(): void {
		$settings = new Settings();
		$saved    = $settings->save( array( 'lottery_enabled' => 1 ) );

		$this->assertSame( 1, $saved['lottery_enabled'] );
		$this->assertSame( 10, $saved['lottery_wheel_cost'] );
		$this->assertTrue( ( new Settings() )->bool( 'lottery_enabled' ) );
	}

	/**
	 * Points costs are integers after sanitizing.
	 *
	 * @return void
	 */
	public function test_points_cost_is_integer(): void {
		$out = Settings::sanitize( array( 'lottery_wheel_cost' => 10.9 ) );

		$this->assertSame( 10, $out['lottery_wheel_cost'] );
	}

	/**
	 * A card save only accepts keys owned by that card.
	 *
	 * @return void
	 */
	public function test_save_card_drops_foreign_keys(): void {
		$saved = ( new Settings() )->save_card(
			'risk',
			array(
				'lottery_limit_user_2s' => 3,
				'lottery_enabled'       => 1,
				'lottery_notice'        => 'x',
			)
		);

		$this->assertSame( 3, $saved['lottery_limit_user_2s'] );
		$this->assertSame( 0, $saved['lottery_enabled'] );
		$this->assertSame( '', $saved['lottery_notice'] );
	}

	/**
	 * The campaign card writes one window parameter, never two.
	 *
	 * @return void
	 */
	public function test_campaign_card_saves_one_window_parameter(): void {
		$saved = ( new Settings() )->save_card(
			'campaign',
			array(
				'lottery_window' => array(
					'start' => '2026-12-01 10:00',
					'end'   => '2026-12-31 23:59',
				),
				'lottery_enabled' => 1,
			)
		);

		$this->assertSame(
			array( 'start' => '2026-12-01 10:00', 'end' => '2026-12-31 23:59' ),
			$saved['lottery_window']
		);

		$stored = get_option( Settings::OPTION );
		$this->assertSame( array( 'start' => '2026-12-01 10:00', 'end' => '2026-12-31 23:59' ), $stored['lottery_window'] );
		$this->assertArrayNotHasKey( 'lottery_start_at', $stored );
		$this->assertArrayNotHasKey( 'lottery_end_at', $stored );
		$this->assertSame( 1, $stored['lottery_enabled'] );
	}

	/**
	 * Unknown cards are rejected.
	 *
	 * @return void
	 */
	public function test_save_card_rejects_unknown_card(): void {
		$this->expectException( InvalidArgumentException::class );

		( new Settings() )->save_card( 'nope', array() );
	}
}
