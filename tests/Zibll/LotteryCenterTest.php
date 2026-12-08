<?php
/**
 * Tests for the user-center lottery tab.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Support\Hook_Loader;
use Sakura\ImageOptimizer\Zibll\Lottery\Frontend\Center;

/**
 * Row formatting, hook surface and markup escaping.
 */
final class LotteryCenterTest extends TestCase {

	/**
	 * The tab registers its four Zibll hooks without booting WordPress.
	 *
	 * @return void
	 */
	public function test_registers_user_center_hooks(): void {
		$hooks = new Hook_Loader();

		( new Center() )->register_hooks( $hooks );

		$filters = array_column( $hooks->filters(), 'hook' );
		$actions = array_column( $hooks->actions(), 'hook' );

		$this->assertContains( 'user_ctnter_main_tabs_array', $filters );
		$this->assertContains( 'zib_user_center_page_sidebar_button_1_args', $filters );
		$this->assertContains( 'main_user_tab_content_lottery', $filters );
		$this->assertContains( 'wp_enqueue_scripts', $actions );
	}

	/**
	 * One tab, not two.
	 *
	 * @return void
	 */
	public function test_tabs_add_single_lottery_tab(): void {
		$tabs = ( new Center() )->tabs( array() );

		$this->assertArrayHasKey( 'lottery', $tabs );
		$this->assertSame( '抽奖中心', $tabs['lottery']['title'] );
		$this->assertCount( 1, $tabs );

		$this->assertSame( $tabs, ( new Center() )->tabs( $tabs ) );
	}

	/**
	 * The sidebar entry is appended once.
	 *
	 * @return void
	 */
	public function test_sidebar_appends_one_entry(): void {
		$buttons = ( new Center() )->sidebar(
			array(
				array(
					'html' => '',
					'icon' => '<i class="fa fa-cart"></i>',
					'name' => '购物车',
					'tab'  => 'cart',
				),
			)
		);

		$this->assertCount( 2, $buttons );
		$this->assertSame( 'lottery', $buttons[1]['tab'] );
		$this->assertSame( '抽奖中心', $buttons[1]['name'] );
		$this->assertStringContainsString( '<svg', $buttons[1]['icon'] );

		$this->assertSame( $buttons, ( new Center() )->sidebar( $buttons ) );
	}

	/**
	 * Points are described by the amount.
	 *
	 * @return void
	 */
	public function test_points_row(): void {
		$row = Center::format_row(
			$this->row(
				array(
					'game'        => 'wheel',
					'prize_name'  => '积分 +10',
					'prize_type'  => 'points',
					'prize_value' => '10.00',
					'award_status' => 'awarded',
				)
			)
		);

		$this->assertSame( '积分奖励', $row['headline'] );
		$this->assertSame( '+10 积分', $row['value_label'] );
		$this->assertSame( '积分', $row['type_label'] );
		$this->assertSame( '已到账', $row['status_label'] );
		$this->assertSame( 'success', $row['tone'] );
		$this->assertSame( '', $row['secondary'] );
		$this->assertSame( '幸运转盘', $row['game_label'] );
		$this->assertSame( '2026-12-06 18:30', $row['time'] );
	}

	/**
	 * Balance uses the same type-first headline and a currency value.
	 *
	 * @return void
	 */
	public function test_balance_row(): void {
		$row = Center::format_row(
			$this->row(
				array(
					'game'        => 'dice',
					'prize_name'  => '红包',
					'prize_type'  => 'balance',
					'prize_value' => '0.05',
					'award_status' => 'awarded',
				)
			)
		);

		$this->assertSame( '余额奖励', $row['headline'] );
		$this->assertSame( '¥0.05', $row['value_label'] );
		$this->assertSame( '红包', $row['secondary'] );
		$this->assertSame( '已到账', $row['status_label'] );
	}

	/**
	 * Card rows expose both copyable fields.
	 *
	 * @return void
	 */
	public function test_card_row_codes(): void {
		$row = Center::format_row(
			$this->row(
				array(
					'prize_name'    => '卡密-积分兑换卡',
					'prize_type'    => 'zib_card_pass',
					'prize_payload' => wp_json_encode(
						array(
							'card'          => '85240718108448017544',
							'password'      => 'R9ImtonAVgIOQFxMHovhQsm3YiXKVNTrdLD',
							'card_name'     => '卡号',
							'password_name' => '密码',
						)
					),
					'award_status'  => 'card_ready',
				)
			)
		);

		$this->assertSame( '卡密-积分兑换卡', $row['headline'] );
		$this->assertSame( '卡密已发放', $row['status_label'] );
		$this->assertCount( 2, $row['codes'] );
		$this->assertSame( '卡号', $row['codes'][0]['label'] );
		$this->assertSame( '85240718108448017544', $row['codes'][0]['value'] );
		$this->assertSame( '密码', $row['codes'][1]['label'] );
		$this->assertStringContainsString( 'R9ImtonA', $row['codes'][1]['value'] );
	}

	/**
	 * Coupon rows carry the code and the expiry note.
	 *
	 * @return void
	 */
	public function test_coupon_row_code_and_expiry(): void {
		$row = Center::format_row(
			$this->row(
				array(
					'prize_name'    => '抽奖大促',
					'prize_type'    => 'coupon',
					'prize_payload' => wp_json_encode(
						array(
							'coupon_code' => 'JSEthHpD',
							'card_name'   => '抽奖大促',
							'expire_time' => '1790000000',
						)
					),
					'award_status'  => 'coupon_ready',
				)
			)
		);

		$this->assertSame( '抽奖大促', $row['headline'] );
		$this->assertSame( '优惠券', $row['type_label'] );
		$this->assertSame( '已发放', $row['status_label'] );
		$this->assertCount( 1, $row['codes'] );
		$this->assertSame( '优惠码', $row['codes'][0]['label'] );
		$this->assertSame( 'JSEthHpD', $row['codes'][0]['value'] );
		$this->assertStringContainsString( '2026-09-21', $row['note'] );
	}

	/**
	 * Physical prizes still waiting for an address are claimable.
	 *
	 * @return void
	 */
	public function test_physical_pending_row_is_claimable(): void {
		$row = Center::format_row(
			$this->row(
				array(
					'prize_name'   => '测试实物奖品',
					'prize_type'   => 'physical',
					'award_status' => 'pending_claim',
				)
			)
		);

		$this->assertTrue( $row['claimable'] );
		$this->assertSame( '填写领取信息', $row['claim_label'] );
		$this->assertSame( '待领取', $row['status_label'] );
		$this->assertSame( 'warning', $row['tone'] );
		$this->assertStringContainsString( '收货信息', $row['note'] );
	}

	/**
	 * A submitted claim can still be corrected.
	 *
	 * @return void
	 */
	public function test_physical_submitted_row_can_be_updated(): void {
		$row = Center::format_row(
			$this->row(
				array(
					'prize_name'   => '测试实物奖品',
					'prize_type'   => 'physical',
					'award_status' => 'claim_submitted',
				)
			)
		);

		$this->assertTrue( $row['claimable'] );
		$this->assertSame( '修改领取信息', $row['claim_label'] );
		$this->assertSame( '待发货', $row['status_label'] );
		$this->assertStringContainsString( '等待发货', $row['note'] );
	}

	/**
	 * Virtual prizes wait for manual delivery.
	 *
	 * @return void
	 */
	public function test_virtual_row(): void {
		$row = Center::format_row(
			$this->row(
				array(
					'prize_name'   => '会员兑换码',
					'prize_type'   => 'virtual',
					'award_status' => 'manual_pending',
				)
			)
		);

		$this->assertSame( '会员兑换码', $row['headline'] );
		$this->assertSame( '待领取', $row['status_label'] );
		$this->assertSame( 'warning', $row['tone'] );
		$this->assertTrue( $row['claimable'], '虚拟奖品同样需要用户填写接收信息' );
		$this->assertSame( '填写接收信息', $row['claim_label'] );
		$this->assertStringContainsString( '接收账号', $row['note'] );
	}

	/**
	 * A cancelled virtual prize still explains why it is not delivered.
	 *
	 * @return void
	 */
	public function test_cancelled_virtual_row_has_a_note(): void {
		$row = Center::format_row(
			$this->row(
				array(
					'prize_name'   => '会员兑换码',
					'prize_type'   => 'virtual',
					'award_status' => 'cancelled',
				)
			)
		);

		$this->assertSame( '已取消', $row['status_label'] );
		$this->assertStringContainsString( '已取消', $row['note'] );
	}

	/**
	 * Empty prizes never look like a delivered award.
	 *
	 * @return void
	 */
	public function test_none_row_is_neutral(): void {
		$row = Center::format_row(
			$this->row(
				array(
					'prize_name'   => '谢谢参与',
					'prize_type'   => 'none',
					'prize_value'  => '0.00',
					'award_status' => 'awarded',
				)
			)
		);

		$this->assertSame( '谢谢参与', $row['headline'] );
		$this->assertSame( '未中奖', $row['status_label'] );
		$this->assertSame( 'neutral', $row['tone'] );
		$this->assertSame( '', $row['value_label'] );
		$this->assertFalse( $row['claimable'] );
	}

	/**
	 * Cancelled prizes stay visible but are toned and muted.
	 *
	 * @return void
	 */
	public function test_cancelled_row_is_muted(): void {
		$row = Center::format_row(
			$this->row(
				array(
					'prize_name'   => '测试实物奖品',
					'prize_type'   => 'physical',
					'award_status' => 'cancelled',
				)
			)
		);
		$html = Center::rows_html( array( $row ) );

		$this->assertSame( '已取消', $row['status_label'] );
		$this->assertSame( 'danger', $row['tone'] );
		$this->assertStringContainsString( 'slc-row is-physical is-muted', $html );
		$this->assertStringNotContainsString( 'data-slc-claim=', $html );
	}

	/**
	 * Every string reaching HTML is escaped, including copy attributes.
	 *
	 * @return void
	 */
	public function test_rows_html_escapes_values(): void {
		$row = Center::format_row(
			$this->row(
				array(
					'prize_name'    => '<script>alert(1)</script>',
					'prize_type'    => 'zib_card_pass',
					'prize_payload' => wp_json_encode(
						array(
							'card'     => 'a"b<c',
							'password' => '<b>secret</b>',
						)
					),
					'award_status'  => 'card_ready',
				)
			)
		);
		$html = Center::rows_html( array( $row ) );

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringContainsString( 'data-slc-copy="a&quot;b&lt;c"', $html );
		$this->assertStringContainsString( '&lt;b&gt;secret&lt;/b&gt;', $html );
	}

	/**
	 * Pager mirrors the admin component: 10/20/30, range summary and pages.
	 *
	 * @return void
	 */
	public function test_pager_markup_uses_ten_row_default(): void {
		$html = Center::pager_html( 'wins', 'high', 1, 10, 36 );

		$this->assertStringContainsString( 'data-slc-pager="wins"', $html );
		$this->assertStringContainsString( 'data-slc-per="10" aria-pressed="true"', $html );
		$this->assertStringContainsString( 'data-slc-per="20"', $html );
		$this->assertStringContainsString( 'data-slc-per="30"', $html );
		$this->assertStringContainsString( '显示 1–10 条 · 共 36 条', $html );
		$this->assertStringContainsString( '1 / 4', $html );
		$this->assertStringContainsString( 'data-slc-page="2"', $html );
		$this->assertStringContainsString( 'disabled aria-label="上一页"', $html );
	}

	/**
	 * The pager disappears when there is nothing to page.
	 *
	 * @return void
	 */
	public function test_pager_is_empty_without_rows(): void {
		$this->assertSame( '', Center::pager_html( 'all', 'all', 1, 10, 0 ) );
	}

	/**
	 * Row fixture.
	 *
	 * @param array<string,mixed> $overrides Column overrides.
	 * @return object
	 */
	private function row( array $overrides = array() ): object {
		return (object) array_merge(
			array(
				'id'            => 39,
				'game'          => 'scratch',
				'prize_name'    => '测试奖品',
				'prize_type'    => 'points',
				'prize_value'   => '0.00',
				'prize_payload' => '',
				'award_status'  => 'awarded',
				'created_at'    => '2026-12-06 18:30:45',
			),
			$overrides
		);
	}
}
