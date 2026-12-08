<?php
/**
 * Lottery user-center tab: one "抽奖中心" entry that shows every draw and win.
 *
 * The tab is server-rendered (Zibll loads the body over its own AJAX when the
 * tab is first opened), so the first paint already contains both lists. Only
 * pagination, the view switch, copy buttons and the physical-prize claim form
 * need JavaScript; they all use the small lottery-center bundle.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Frontend;

use Sakura\ImageOptimizer\Support\Hook_Loader;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Requests;

/**
 * User-center integration and server-side row rendering.
 */
final class Center {

	/**
	 * Zibll user-center tab key. It matches the theme's `[A-Za-z]+` rewrite,
	 * so a direct visit to `/user/lottery` resolves without a custom rule.
	 */
	public const TAB = 'lottery';

	/**
	 * Rows per page.
	 */
	public const PER_PAGE = 10;

	/**
	 * Per-page choices exposed by the pager.
	 */
	public const PER_PAGE_OPTIONS = array( 10, 20, 30 );

	/**
	 * Views in display order.
	 */
	public const VIEWS = array( 'all', 'wins' );

	/**
	 * Filters exposed in the wins view.
	 */
	public const FILTERS = array( 'all', 'high', 'zib_card_pass', 'coupon', 'physical', 'virtual', 'points', 'balance' );

	/**
	 * Prize types that are not points/balance and need a manual step.
	 */
	public const HIGH_TYPES = array( 'zib_card_pass', 'coupon', 'physical', 'virtual' );

	/**
	 * Register the user-center surface.
	 *
	 * @param Hook_Loader $hooks Hook loader.
	 * @return void
	 */
	public function register_hooks( Hook_Loader $hooks ): void {
		$hooks->add_filter( 'user_ctnter_main_tabs_array', array( $this, 'tabs' ) );
		$hooks->add_filter( 'zib_user_center_page_sidebar_button_1_args', array( $this, 'sidebar' ) );
		$hooks->add_filter( 'main_user_tab_content_lottery', array( $this, 'content' ), 10, 2 );
		$hooks->add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the single lottery tab.
	 *
	 * @param array<string,array<string,string>> $tabs Existing tabs.
	 * @return array<string,array<string,string>>
	 */
	public function tabs( array $tabs ): array {
		if ( get_current_user_id() < 1 || isset( $tabs[ self::TAB ] ) ) {
			return $tabs;
		}

		$title = __( '抽奖中心', 'sakura-imgopt' );

		$tabs[ self::TAB ] = array(
			'title'         => $title,
			'nav_attr'      => 'drawer-title="' . esc_attr( $title ) . '"',
			'content_class' => 'author-user-con',
			'loader'        => $this->loader(),
		);

		return $tabs;
	}

	/**
	 * Add the sidebar entry to Zibll's "我的服务" card.
	 *
	 * The old plugin appended two buttons there (records and prizes); the new
	 * surface is one entry that owns both views.
	 *
	 * @param array<int,array<string,string>> $buttons Existing buttons.
	 * @return array<int,array<string,string>>
	 */
	public function sidebar( array $buttons ): array {
		if ( get_current_user_id() < 1 ) {
			return $buttons;
		}

		foreach ( $buttons as $button ) {
			if ( isset( $button['tab'] ) && self::TAB === $button['tab'] ) {
				return $buttons;
			}
		}

		$buttons[] = array(
			'html' => '',
			'icon' => $this->sidebar_icon(),
			'name' => __( '抽奖中心', 'sakura-imgopt' ),
			'tab'  => self::TAB,
		);

		return $buttons;
	}

	/**
	 * Render the tab body.
	 *
	 * @param string $html Existing content from earlier filters.
	 * @param mixed  $opt  Tab options supplied by the theme.
	 * @return string
	 */
	public function content( string $html, $opt ): string {
		unset( $opt );

		if ( get_current_user_id() < 1 ) {
			return $html;
		}

		$markup = $this->render();

		if ( '' === $markup ) {
			return $html;
		}

		/*
		 * Zibll replaces a tab body with the `.ajax-item` block of the fetched
		 * page. Wrap the island the same way the theme's own helpers do, so the
		 * first AJAX switch keeps the markup instead of showing an empty pager.
		 */
		if ( function_exists( 'zib_get_ajax_ajaxpager_one_centent' ) ) {
			return (string) zib_get_ajax_ajaxpager_one_centent( $markup );
		}

		return '<div class="ajax-item">' . $markup . '</div>';
	}

	/**
	 * Enqueue the tab assets on any user-center request.
	 *
	 * Zibll loads an inactive tab over AJAX, and that request does not run
	 * wp_enqueue_scripts again. Loading the small bundle on the user-center
	 * page itself means the injected tab already has its behavior.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		if ( get_current_user_id() < 1 || ! $this->is_user_center_page() ) {
			return;
		}

		Assets::enqueue_center();
		wp_localize_script( Assets::CENTER_SCRIPT, 'sakuraLotteryCenter', $this->script_data() );
	}

	/**
	 * One page for the pagination endpoint.
	 *
	 * @param string $view     all|wins.
	 * @param int    $page     Page number.
	 * @param int    $per_page Page size.
	 * @param string $filter   Prize filter for the wins view.
	 * @return array{html:string,pager_html:string,empty_html:string,page:int,per_page:int,total:int,pages:int,from:int,to:int,has_more:bool,view:string,filter:string}
	 */
	public function page( string $view, int $page = 1, int $per_page = self::PER_PAGE, string $filter = 'all' ): array {
		$view     = self::normalize_view( $view );
		$filter   = 'wins' === $view ? self::normalize_filter( $filter ) : 'all';
		$page     = max( 1, $page );
		$per_page = self::normalize_per_page( $per_page );
		$out      = array(
			'html'       => '',
			'pager_html' => '',
			'empty_html' => self::empty_filter_html(),
			'page'       => $page,
			'per_page'   => $per_page,
			'total'      => 0,
			'pages'      => 0,
			'from'       => 0,
			'to'         => 0,
			'has_more'   => false,
			'view'       => $view,
			'filter'     => $filter,
		);
		$user_id  = (int) get_current_user_id();

		if ( $user_id < 1 ) {
			return $out;
		}

		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return $out;
		}

		$requests = Context::create( $wpdb )->requests();
		$total    = $requests->count_user_records( $user_id, 'wins' === $view, $filter );
		$pages    = $total > 0 ? (int) ceil( $total / $per_page ) : 0;

		if ( $pages > 0 ) {
			$page = min( $page, $pages );
		}

		$items    = $this->query_page( $requests, $user_id, $view, $page, $total, $per_page, $filter );
		$from     = $total > 0 ? ( ( $page - 1 ) * $per_page ) + 1 : 0;
		$to       = $total > 0 ? min( $total, $page * $per_page ) : 0;

		$out['page']       = $page;
		$out['pages']      = $pages;
		$out['from']       = $from;
		$out['to']         = $to;
		$out['total']      = $total;
		$out['has_more']   = $page < $pages;
		$out['html']       = self::rows_html( self::format_items( $items ) );
		$out['pager_html'] = self::pager_html( $view, $filter, $page, $per_page, $total );

		return $out;
	}

	/**
	 * Build the tab payload.
	 *
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$user_id = (int) get_current_user_id();
		$stats   = array( 'draws' => 0, 'wins' => 0, 'pending' => 0, 'high' => 0, 'types' => array() );
		$views   = array();

		foreach ( self::VIEWS as $view ) {
			$views[ $view ] = array(
				'items'    => array(),
				'html'     => '',
				'total'    => 0,
				'page'     => 1,
				'per_page' => self::PER_PAGE,
				'pages'    => 0,
				'from'     => 0,
				'to'       => 0,
				'has_more' => false,
				'pager'    => '',
			);
		}

		if ( $user_id > 0 ) {
			global $wpdb;

			if ( $wpdb instanceof \wpdb ) {
				$requests = Context::create( $wpdb )->requests();
				$stats    = $requests->user_record_summary( $user_id );
				$stats['high'] = self::high_count( $stats['types'] );

				foreach ( self::VIEWS as $view ) {
					$total               = 'wins' === $view ? $stats['wins'] : $stats['draws'];
					$items               = $this->query_page( $requests, $user_id, $view, 1, $total, self::PER_PAGE, 'all' );
					$views[ $view ]['items']    = self::format_items( $items );
					$views[ $view ]['html']     = self::rows_html( $views[ $view ]['items'] );
					$views[ $view ]['total']    = $total;
					$views[ $view ]['pages']    = $total > 0 ? (int) ceil( $total / self::PER_PAGE ) : 0;
					$views[ $view ]['from']     = $total > 0 ? 1 : 0;
					$views[ $view ]['to']       = min( $total, self::PER_PAGE );
					$views[ $view ]['has_more'] = $total > self::PER_PAGE;
					$views[ $view ]['pager']    = self::pager_html( $view, 'all', 1, self::PER_PAGE, $total );
				}
			}
		}

		return array(
			'stats'     => $stats,
			'views'     => $views,
			'filters'   => self::filter_options( $stats ),
			'spotlight' => self::spotlight( $stats ),
			'urls'      => array(
				'lucky' => self::entry_url(),
			),
		);
	}

	/**
	 * Lottery entry permalink: the page that carries the template, else the site home.
	 *
	 * @return string
	 */
	private static function entry_url(): string {
		$url = Page::entry_url();

		return '' !== $url ? $url : home_url( '/' );
	}

	/**
	 * Live counters for the hero card, used by the refresh button.
	 *
	 * Same numbers the first paint uses, so the card can be updated without a
	 * full page reload; the row list is refreshed separately by the caller.
	 *
	 * @return array<string,mixed>
	 */
	public function summary(): array {
		$user_id = (int) get_current_user_id();
		$stats   = array( 'draws' => 0, 'wins' => 0, 'pending' => 0, 'high' => 0, 'types' => array() );

		if ( $user_id > 0 ) {
			global $wpdb;

			if ( $wpdb instanceof \wpdb ) {
				$requests      = Context::create( $wpdb )->requests();
				$stats         = $requests->user_record_summary( $user_id );
				$stats['high'] = self::high_count( $stats['types'] );
			}
		}

		return array(
			'stats'     => array(
				'draws'   => (int) ( $stats['draws'] ?? 0 ),
				'wins'    => (int) ( $stats['wins'] ?? 0 ),
				'pending' => (int) ( $stats['pending'] ?? 0 ),
				'high'    => (int) ( $stats['high'] ?? 0 ),
			),
			'display'   => array(
				'draws'   => number_format_i18n( (int) ( $stats['draws'] ?? 0 ) ),
				'wins'    => number_format_i18n( (int) ( $stats['wins'] ?? 0 ) ),
				'pending' => number_format_i18n( (int) ( $stats['pending'] ?? 0 ) ),
			),
			'spotlight' => self::spotlight( $stats ),
			'filters'   => self::filter_options( $stats ),
		);
	}

	/**
	 * Render the tab view.
	 *
	 * @return string
	 */
	private function render(): string {
		$template = SAKURA_TOOLS_PATH . 'includes/views/lottery-center-tab.php';

		if ( ! is_readable( $template ) ) {
			return '';
		}

		$data = $this->build();

		ob_start();
		include $template;
		$rendered = ob_get_clean();

		return is_string( $rendered ) ? $rendered : '';
	}

	/**
	 * Query one page only when the total says it can exist.
	 *
	 * @param Requests $requests Requests repository.
	 * @param int      $user_id  User ID.
	 * @param string   $view     all|wins.
	 * @param int      $page     Page.
	 * @param int      $total    Total rows for the view.
	 * @param int      $per_page Page size.
	 * @param string   $filter   Prize filter.
	 * @return array<int,object>
	 */
	private function query_page( Requests $requests, int $user_id, string $view, int $page, int $total, int $per_page, string $filter = 'all' ): array {
		if ( $total < 1 || ( ( $page - 1 ) * $per_page ) >= $total ) {
			return array();
		}

		$rows = $requests->user_records( $user_id, 'wins' === $view, $page, $per_page, $filter );

		// Attach the shipping record of a whole page in one query: a physical row
		// shows its tracking number right in the list.
		global $wpdb;
		if ( $rows && $wpdb instanceof \wpdb ) {
			$claims = Context::create( $wpdb )->claims_service()->tracking_map( array_map( static fn( $row ) => (int) ( $row->id ?? 0 ), $rows ) );
			foreach ( $rows as $row ) {
				$row->_tracking = $claims[ (int) ( $row->id ?? 0 ) ] ?? array();
			}
		}

		return $rows;
	}

	/**
	 * Format raw rows.
	 *
	 * @param array<int,object> $rows Request rows.
	 * @return array<int,array<string,mixed>>
	 */
	private static function format_items( array $rows ): array {
		$items = array();

		foreach ( $rows as $row ) {
			$items[] = self::format_row( $row );
		}

		return $items;
	}

	/**
	 * Turn one stored request into the public row shape.
	 *
	 * Public so tests (and a future template) can exercise the mapping without
	 * a database; every value is escaped only when it reaches markup.
	 *
	 * @param object $row Request row.
	 * @return array<string,mixed>
	 */
	public static function format_row( object $row ): array {
		$type    = sanitize_key( (string) ( $row->prize_type ?? '' ) );
		$status  = sanitize_key( (string) ( $row->award_status ?? '' ) );
		$value   = (float) ( $row->prize_value ?? 0 );
		$name    = trim( (string) ( $row->prize_name ?? '' ) );
		$game    = sanitize_key( (string) ( $row->game ?? '' ) );
		$created = (string) ( $row->created_at ?? '' );
		$payload = self::payload( $row );
		$codes   = self::codes( $type, $payload );
		$time    = '' !== $created ? (string) mysql2date( 'Y-m-d H:i', $created ) : '—';

		if ( '' === $type ) {
			$type = 'other';
		}

		return array(
			'id'           => (int) ( $row->id ?? 0 ),
			'game'         => $game,
			'game_label'   => Labels::game_label( $game ),
			'game_icon'    => Labels::game_icon( $game ),
			'type'         => $type,
			'type_label'   => Labels::prize_type_label( $type ),
			'type_icon'    => Labels::type_icon( $type ),
			'headline'     => Labels::headline( $type, $name ),
			'secondary'    => Labels::secondary( $type, $name ),
			'value_label'  => Labels::value_label( $type, $value ),
			'prize_name'   => $name,
			'status'       => $status,
			'status_label' => Labels::status_label( $type, $value, $status ),
			'tone'         => Labels::status_tone( $type, $status ),
			'time'         => $time,
			'iso'          => '' !== $created ? (string) mysql2date( 'c', $created, false ) : '',
			'codes'        => $codes,
			'tracking'     => is_array( $row->_tracking ?? null ) ? $row->_tracking : array(),
			'note'         => self::note( $type, $status, $payload, $codes ),
			'claimable'    => in_array( $type, array( 'physical', 'virtual' ), true )
				&& in_array( $status, array( 'pending_claim', 'manual_pending', 'claim_submitted' ), true ),
			'claim_label'  => 'claim_submitted' === $status
				? ( 'virtual' === $type ? __( '修改接收信息', 'sakura-imgopt' ) : __( '修改领取信息', 'sakura-imgopt' ) )
				: ( 'virtual' === $type ? __( '填写接收信息', 'sakura-imgopt' ) : __( '填写领取信息', 'sakura-imgopt' ) ),
		);
	}

	/**
	 * Decode the stored prize payload.
	 *
	 * @param object $row Request row.
	 * @return array<string,mixed>
	 */
	private static function payload( object $row ): array {
		$raw = (string) ( $row->prize_payload ?? '' );

		if ( '' === $raw ) {
			return array();
		}

		$payload = json_decode( $raw, true );

		if ( ! is_array( $payload ) && function_exists( 'maybe_unserialize' ) ) {
			$payload = maybe_unserialize( $raw );
		}

		return is_array( $payload ) ? $payload : array();
	}

	/**
	 * Copyable codes for card/coupon prizes.
	 *
	 * @param string              $type    Prize type.
	 * @param array<string,mixed> $payload Stored payload.
	 * @return array<int,array{label:string,value:string}>
	 */
	private static function codes( string $type, array $payload ): array {
		$out = array();

		if ( 'zib_card_pass' === $type ) {
			$card     = trim( (string) ( $payload['card'] ?? '' ) );
			$password = trim( (string) ( $payload['password'] ?? '' ) );

			if ( '' !== $card ) {
				$out[] = array(
					'label' => trim( (string) ( $payload['card_name'] ?? '' ) ) ?: __( '卡号', 'sakura-imgopt' ),
					'value' => $card,
				);
			}
			if ( '' !== $password ) {
				$out[] = array(
					'label' => trim( (string) ( $payload['password_name'] ?? '' ) ) ?: __( '卡密', 'sakura-imgopt' ),
					'value' => $password,
				);
			}

			return $out;
		}

		if ( 'coupon' === $type ) {
			$code = trim( (string) ( $payload['coupon_code'] ?? $payload['code'] ?? $payload['password'] ?? '' ) );

			if ( '' !== $code ) {
				$out[] = array(
					'label' => __( '优惠码', 'sakura-imgopt' ),
					'value' => $code,
				);
			}
		}

		return $out;
	}

	/**
	 * Visitor-facing hint for one row.
	 *
	 * @param string              $type    Prize type.
	 * @param string              $status  Award status.
	 * @param array<string,mixed> $payload Stored payload.
	 * @param array<int,array{label:string,value:string}> $codes Decoded codes.
	 * @return string
	 */
	private static function note( string $type, string $status, array $payload, array $codes ): string {
		if ( 'none' === $type ) {
			return '';
		}

		if ( in_array( $type, array( 'points', 'balance' ), true ) ) {
			return 'awarded' === $status
				? __( '奖励已自动到账。', 'sakura-imgopt' )
				: __( '奖励正在发放，请稍后刷新查看。', 'sakura-imgopt' );
		}

		if ( 'zib_card_pass' === $type ) {
			if ( 'card_ready' === $status ) {
				return $codes
					? __( '请及时复制保存，卡密仅对领取账号可见。', 'sakura-imgopt' )
					: __( '卡密已发放，请联系管理员获取。', 'sakura-imgopt' );
			}

			return __( '卡密正在发放，请稍后刷新查看。', 'sakura-imgopt' );
		}

		if ( 'coupon' === $type ) {
			if ( 'coupon_ready' === $status && ! $codes ) {
				return __( '优惠券已发放，请联系管理员获取。', 'sakura-imgopt' );
			}

			$note = 'coupon_ready' === $status
				? __( '请在下单结算时使用优惠码。', 'sakura-imgopt' )
				: __( '优惠券正在生成，请稍后刷新查看。', 'sakura-imgopt' );
			$expiry = self::expiry( $payload );

			if ( '' !== $expiry ) {
				$note .= ' ' . sprintf(
					/* translators: %s: coupon expiry date. */
					__( '有效期至 %s。', 'sakura-imgopt' ),
					$expiry
				);
			}

			return $note;
		}

		if ( 'virtual' === $type ) {
			$labels = array(
				'manual_pending'  => __( '请填写接收账号，我们会尽快发放。', 'sakura-imgopt' ),
				'claim_submitted' => __( '接收信息已提交，等待发放。', 'sakura-imgopt' ),
				'fulfilled'       => __( '奖品已发放，请查看发放内容。', 'sakura-imgopt' ),
				'cancelled'       => __( '该奖品已取消，未继续发放。', 'sakura-imgopt' ),
				'failed'          => __( '奖品发放失败，请联系管理员。', 'sakura-imgopt' ),
			);

			return (string) ( $labels[ $status ] ?? '' );
		}

		if ( 'physical' === $type ) {
			$labels = array(
				'pending_claim'   => __( '请填写收货信息，我们会尽快安排发货。', 'sakura-imgopt' ),
				'claim_submitted' => __( '领取信息已提交，等待发货。', 'sakura-imgopt' ),
				'shipped'         => __( '已发货，请注意查收。', 'sakura-imgopt' ),
				'fulfilled'       => __( '奖品已发放完成。', 'sakura-imgopt' ),
				'cancelled'       => __( '该奖品已取消，未继续发放。', 'sakura-imgopt' ),
				'failed'          => __( '奖品发放失败，请联系管理员。', 'sakura-imgopt' ),
			);

			return (string) ( $labels[ $status ] ?? '' );
		}

		return '';
	}

	/**
	 * Human date for a coupon expiry field.
	 *
	 * @param array<string,mixed> $payload Stored payload.
	 * @return string
	 */
	private static function expiry( array $payload ): string {
		$raw = trim( (string) ( $payload['expire_time'] ?? '' ) );

		if ( '' === $raw ) {
			return '';
		}

		if ( preg_match( '/^\d+$/', $raw ) ) {
			$timestamp = (int) $raw;

			if ( $timestamp <= 0 ) {
				return '';
			}

			if ( $timestamp > 999999999 ) {
				return function_exists( 'wp_date' )
					? (string) wp_date( 'Y-m-d', $timestamp )
					: (string) gmdate( 'Y-m-d', $timestamp );
			}
		}

		return $raw;
	}

	/**
	 * Join formatted rows into list markup.
	 *
	 * @param array<int,array<string,mixed>> $items Formatted rows.
	 * @return string
	 */
	public static function rows_html( array $items ): string {
		$html = '';

		foreach ( $items as $item ) {
			$html .= self::row_html( $item );
		}

		return $html;
	}

	/**
	 * One row's markup. Every string crossing into HTML is escaped here.
	 *
	 * @param array<string,mixed> $item Formatted row.
	 * @return string
	 */
	private static function row_html( array $item ): string {
		$type = sanitize_html_class( (string) ( $item['type'] ?? 'other' ) );
		$tone = sanitize_html_class( (string) ( $item['tone'] ?? 'neutral' ) );
		$muted = in_array( (string) ( $item['status'] ?? '' ), array( 'cancelled', 'failed' ), true ) ? ' is-muted' : '';
		$html  = '<article class="slc-row is-' . $type . $muted . '" data-slc-record="' . (int) ( $item['id'] ?? 0 ) . '">';

		$html .= '<span class="slc-row__icon" aria-hidden="true"><i class="fa ' . esc_attr( (string) ( $item['type_icon'] ?? 'fa-trophy' ) ) . '"></i></span>';
		$html .= '<div class="slc-row__body">';
		$html .= '<div class="slc-row__head"><h3 class="slc-row__title">' . esc_html( (string) ( $item['headline'] ?? '' ) ) . '</h3>';

		if ( '' !== (string) ( $item['value_label'] ?? '' ) ) {
			$html .= '<span class="slc-row__amount">' . esc_html( (string) $item['value_label'] ) . '</span>';
		}

		$html .= '</div>';
		$html .= '<div class="slc-row__meta">';
		if ( ! in_array( $type, array( 'points', 'balance', 'none' ), true ) ) {
			$html .= '<span class="slc-type is-' . $type . '">' . esc_html( (string) ( $item['type_label'] ?? '' ) ) . '</span>';
		}

		if ( '' !== (string) ( $item['secondary'] ?? '' ) ) {
			$html .= '<span class="slc-row__secondary">' . esc_html( (string) $item['secondary'] ) . '</span>';
		}

		$html .= '<span class="slc-row__game"><i class="fa ' . esc_attr( (string) ( $item['game_icon'] ?? 'fa-gamepad' ) ) . '" aria-hidden="true"></i>' . esc_html( (string) ( $item['game_label'] ?? '' ) ) . '</span>';

		if ( '' !== (string) ( $item['iso'] ?? '' ) ) {
			$html .= '<time datetime="' . esc_attr( (string) $item['iso'] ) . '">' . esc_html( (string) ( $item['time'] ?? '' ) ) . '</time>';
		} else {
			$html .= '<span>' . esc_html( (string) ( $item['time'] ?? '' ) ) . '</span>';
		}

		$html .= '</div>';

		$codes = is_array( $item['codes'] ?? null ) ? $item['codes'] : array();
		if ( $codes ) {
			$html .= '<div class="slc-codes">';
			foreach ( $codes as $code ) {
				$label = (string) ( $code['label'] ?? __( '兑换码', 'sakura-imgopt' ) );
				$value = (string) ( $code['value'] ?? '' );

				if ( '' === $value ) {
					continue;
				}

				$html .= '<div class="slc-code">';
				$html .= '<span class="slc-code__label">' . esc_html( $label ) . '</span>';
				$html .= '<code class="slc-code__value" data-slc-copy="' . esc_attr( $value ) . '" role="button" tabindex="0" title="' . esc_attr__( '点击复制', 'sakura-imgopt' ) . '">' . esc_html( $value ) . '</code>';
				$html .= '<button type="button" class="slc-copy" data-slc-copy="' . esc_attr( $value ) . '" aria-label="' . esc_attr( sprintf( /* translators: %s: code label. */ __( '复制%s', 'sakura-imgopt' ), $label ) ) . '"><i class="fa fa-copy" aria-hidden="true"></i><span class="slc-copy__label">' . esc_html__( '复制', 'sakura-imgopt' ) . '</span></button>';
				$html .= '</div>';
			}
			$html .= '</div>';
		}

		$tracking = is_array( $item['tracking'] ?? null ) ? $item['tracking'] : array();
		$content  = (string) ( $tracking['content'] ?? '' );
		$tnote    = (string) ( $tracking['note'] ?? '' );
		$tmode    = (string) ( $tracking['mode'] ?? '' );

		// 兑换码给复制按钮；代充没有可复制的码，只展示到账说明。
		if ( '' !== $content || '' !== $tnote ) {
			$tlabel = 'code' === $tmode
				? __( '兑换码', 'sakura-imgopt' )
				: ( 'recharge' === $tmode ? __( '已代充', 'sakura-imgopt' ) : __( '发放内容', 'sakura-imgopt' ) );

			$html .= '<div class="slc-tracking is-virtual">';
			$html .= '<span class="slc-tracking__label">' . esc_html( $tlabel ) . '</span>';
			if ( '' !== $content && 'code' === $tmode ) {
				$html .= '<code class="slc-tracking__number" data-slc-copy="' . esc_attr( $content ) . '" role="button" tabindex="0" title="' . esc_attr__( '点击复制', 'sakura-imgopt' ) . '">' . esc_html( $content ) . '</code>';
				$html .= '<button type="button" class="slc-copy" data-slc-copy="' . esc_attr( $content ) . '" aria-label="' . esc_attr__( '复制兑换码', 'sakura-imgopt' ) . '"><i class="fa fa-copy" aria-hidden="true"></i><span class="slc-copy__label">' . esc_html__( '复制', 'sakura-imgopt' ) . '</span></button>';
			} elseif ( '' !== $content ) {
				$html .= '<span class="slc-tracking__company">' . esc_html( $content ) . '</span>';
			}
			// 代充凭证：缩略图会把行高撑乱。列表里只留一个文字入口，图片点开
			// 后在弹窗里看；入口与备注放在同一行，行高不额外增长。
			$proof_id   = (int) ( $tracking['proof_id'] ?? 0 );
			$proof_full = $proof_id > 0 ? (string) wp_get_attachment_image_url( $proof_id, 'full' ) : '';
			$proof_link = '';

			if ( '' !== $proof_full ) {
				$proof_link  = '<button type="button" class="slc-proof-link" data-slc-proof="' . esc_url( $proof_full ) . '" data-slc-proof-prize="' . esc_attr( (string) ( $item['prize_name'] ?? '' ) ) . '">';
				$proof_link .= '<i class="fa fa-image" aria-hidden="true"></i>';
				$proof_link .= '<span>' . esc_html__( '查看充值凭证', 'sakura-imgopt' ) . '</span>';
				$proof_link .= '</button>';
			}

			$tail = array();
			if ( '' !== $tnote ) {
				$tail[] = esc_html( $tnote );
			}
			if ( '' !== $proof_link ) {
				$tail[] = $proof_link;
			}
			if ( $tail ) {
				$html .= '<span class="slc-tracking__note">' . implode( ' · ', $tail ) . '</span>';
			}

			$html .= '</div>';
		}

		$number = (string) ( $tracking['number'] ?? '' );
		if ( '' !== $number ) {
			$company = (string) ( $tracking['company_name'] ?? '' );
			$html   .= '<div class="slc-tracking">';
			$html   .= '<span class="slc-tracking__label">' . esc_html__( '物流', 'sakura-imgopt' ) . '</span>';
			if ( '' !== $company ) {
				$html .= '<span class="slc-tracking__company">' . esc_html( $company ) . '</span>';
			}
			$html .= '<code class="slc-tracking__number" data-slc-copy="' . esc_attr( $number ) . '" role="button" tabindex="0" title="' . esc_attr__( '点击复制', 'sakura-imgopt' ) . '">' . esc_html( $number ) . '</code>';
			$html .= '<button type="button" class="slc-copy" data-slc-copy="' . esc_attr( $number ) . '" aria-label="' . esc_attr__( '复制运单号', 'sakura-imgopt' ) . '"><i class="fa fa-copy" aria-hidden="true"></i><span class="slc-copy__label">' . esc_html__( '复制', 'sakura-imgopt' ) . '</span></button>';
			if ( '' !== (string) ( $tracking['note'] ?? '' ) ) {
				$html .= '<span class="slc-tracking__note">' . esc_html( (string) $tracking['note'] ) . '</span>';
			}
			$html .= '</div>';
		}

		if ( '' !== (string) ( $item['note'] ?? '' ) ) {
			$html .= '<p class="slc-row__note" data-slc-note>' . esc_html( (string) $item['note'] ) . '</p>';
		}

		$html .= '</div>';
		$html .= '<div class="slc-row__side">';
		$html .= '<span class="slc-status is-' . $tone . '" data-slc-status data-slc-status-code="' . esc_attr( (string) ( $item['status'] ?? '' ) ) . '">' . esc_html( (string) ( $item['status_label'] ?? '' ) ) . '</span>';

		if ( ! empty( $item['claimable'] ) ) {
			$prize = '' !== (string) ( $item['prize_name'] ?? '' ) ? (string) $item['prize_name'] : (string) ( $item['headline'] ?? '' );
			$edit  = 'claim_submitted' === (string) ( $item['status'] ?? '' ) ? ' data-slc-claim-edit="1"' : '';
			$kind  = esc_attr( (string) ( $item['type'] ?? 'physical' ) );
			$html .= '<button type="button" class="slc-action" data-slc-claim="' . (int) ( $item['id'] ?? 0 ) . '" data-slc-prize="' . esc_attr( $prize ) . '" data-slc-claim-type="' . $kind . '"' . $edit . '>' . esc_html( (string) ( $item['claim_label'] ?? __( '填写领取信息', 'sakura-imgopt' ) ) ) . '</button>';
		}

		$html .= '</div></article>';

		return $html;
	}

	/**
	 * Data exposed as `window.sakuraLotteryCenter`.
	 *
	 * @return array<string,mixed>
	 */
	private function script_data(): array {
		return array(
			'rest'    => array(
				'rows'    => esc_url_raw( rest_url( 'sakura-tools/v1/lottery/center/rows' ) ),
				'summary' => esc_url_raw( rest_url( 'sakura-tools/v1/lottery/center/summary' ) ),
				'claim'   => esc_url_raw( rest_url( 'sakura-tools/v1/lottery/claim' ) ),
			),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'strings' => array(
				'network'      => __( '网络请求失败，请稍后重试。', 'sakura-imgopt' ),
				'copy'         => __( '复制', 'sakura-imgopt' ),
				'copied'       => __( '已复制', 'sakura-imgopt' ),
				'claimSuccess' => __( '领取信息已提交。', 'sakura-imgopt' ),
				'claimFailed'  => __( '提交失败，请稍后再试。', 'sakura-imgopt' ),
				'expired'      => __( '页面已过期，请刷新后重试。', 'sakura-imgopt' ),
				'claimSubmit'  => __( '提交领取信息', 'sakura-imgopt' ),
				'submitting'   => __( '提交中…', 'sakura-imgopt' ),
				'cancel'       => __( '取消', 'sakura-imgopt' ),
				'claimSubmittedStatus' => __( '待发货', 'sakura-imgopt' ),
				'claimSubmittedNote'   => __( '领取信息已提交，等待发货。', 'sakura-imgopt' ),
				'modifyClaim'          => __( '修改领取信息', 'sakura-imgopt' ),
				'claimEditHint'        => __( '修改将覆盖之前提交的收货信息。', 'sakura-imgopt' ),
				'claimVirtualTitle'    => __( '填写接收信息', 'sakura-imgopt' ),
				'claimVirtualAccount'  => __( '接收账号', 'sakura-imgopt' ),
				'claimVirtualAccountHint' => __( 'QQ / 邮箱 / 平台账号，用于发放虚拟奖品', 'sakura-imgopt' ),
				'claimVirtualNote'     => __( '补充说明（可选）', 'sakura-imgopt' ),
				'claimVirtualNoteHint' => __( '例如：加好友时请备注用户名', 'sakura-imgopt' ),
				'claimVirtualSubmit'   => __( '提交接收信息', 'sakura-imgopt' ),
				'claimVirtualSuccess'  => __( '接收信息已提交。', 'sakura-imgopt' ),
				'claimVirtualEditHint' => __( '修改将覆盖之前提交的接收信息。', 'sakura-imgopt' ),
				'refresh'              => __( '刷新抽奖数据', 'sakura-imgopt' ),
				'refreshing'           => __( '正在刷新…', 'sakura-imgopt' ),
				'refreshDone'          => __( '数据已更新。', 'sakura-imgopt' ),
				'refreshFailed'        => __( '刷新失败，请稍后重试。', 'sakura-imgopt' ),
				'claimVirtualSubmittedStatus' => __( '待发放', 'sakura-imgopt' ),
				'claimVirtualSubmittedNote'   => __( '接收信息已提交，等待发放。', 'sakura-imgopt' ),
				'claimVirtualModify'          => __( '修改接收信息', 'sakura-imgopt' ),
				/* translators: %s: number of physical prizes waiting for claim. */
				'pendingBadge'         => __( '待领取 %s 件', 'sakura-imgopt' ),
			),
		);
	}

	/**
	 * Whether the current request renders Zibll's user center.
	 *
	 * @return bool
	 */
	private function is_user_center_page(): bool {
		$query = (string) get_query_var( 'user_center' );

		if ( '' === $query && isset( $_GET['user_center'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing.
			$query = sanitize_key( wp_unslash( (string) $_GET['user_center'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing.
		}

		if ( '' !== $query ) {
			return true;
		}

		$slug = 'user';

		if ( function_exists( '_pz' ) ) {
			$configured = trim( (string) _pz( 'user_center_rewrite_slug', 'user' ), '/' );
			$slug       = '' !== $configured ? $configured : $slug;
		}

		$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Read-only routing.

		return (bool) preg_match( '#/' . preg_quote( $slug, '#' ) . '(/|$)#', $path );
	}

	/**
	 * Placeholder shown by Zibll while the tab loads.
	 *
	 * @return string
	 */
	private function loader(): string {
		return '<div class="zib-widget"><div class="placeholder k1 mb10"></div><div class="placeholder k1 mb10"></div><div class="placeholder s1 mb10"></div><div class="placeholder k1"></div></div>';
	}

	/**
	 * Colored gift mark used in Zibll's "我的服务" icon slot.
	 *
	 * @return string
	 */
	private function sidebar_icon(): string {
		return '<svg class="icon" width="22" height="22" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
			. '<rect x="1" y="1" width="22" height="22" rx="6" fill="#fff2e6"></rect>'
			. '<rect x="3.6" y="9" width="16.8" height="10.3" rx="1.3" fill="#ffb15c"></rect>'
			. '<rect x="3.2" y="6.6" width="17.6" height="3.2" rx="1" fill="#ff8a2a"></rect>'
			. '<rect x="10.9" y="6.6" width="2.2" height="12.7" fill="#fff7ec"></rect>'
			. '<path d="M12 6.8c-2.8 0-4.5-1.1-4.5-2.5 0-1.2 1.3-2 2.5-1.4C11.2 3.5 12 5 12 6.8z" fill="#e75e50"></path>'
			. '<path d="M12 6.8c2.8 0 4.5-1.1 4.5-2.5 0-1.2-1.3-2-2.5-1.4C12.8 3.5 12 5 12 6.8z" fill="#e75e50"></path>'
			. '</svg>';
	}

	/**
	 * Pager markup, mirroring the plugin admin's pagination component.
	 *
	 * @param string $view     all|wins.
	 * @param string $filter   Prize filter.
	 * @param int    $page     Current page.
	 * @param int    $per_page Page size.
	 * @param int    $total    Total rows.
	 * @return string
	 */
	public static function pager_html( string $view, string $filter, int $page, int $per_page, int $total ): string {
		$view     = self::normalize_view( $view );
		$filter   = 'wins' === $view ? self::normalize_filter( $filter ) : 'all';
		$per_page = self::normalize_per_page( $per_page );
		$total    = max( 0, $total );

		if ( $total < 1 ) {
			return '';
		}

		$pages = max( 1, (int) ceil( $total / $per_page ) );
		$page  = max( 1, min( $page, $pages ) );
		$from  = ( ( $page - 1 ) * $per_page ) + 1;
		$to    = min( $total, $page * $per_page );
		$html  = '<nav class="slc-pager" data-slc-pager="' . esc_attr( $view ) . '" data-slc-filter="' . esc_attr( $filter ) . '" data-slc-page="' . (int) $page . '" data-slc-per="' . (int) $per_page . '" aria-label="' . esc_attr__( '分页', 'sakura-imgopt' ) . '">';

		$html .= '<div class="slc-pager__sizes" role="group" aria-label="' . esc_attr__( '每页显示条数', 'sakura-imgopt' ) . '">';
		$html .= '<span>' . esc_html__( '每页', 'sakura-imgopt' ) . '</span>';

		foreach ( self::PER_PAGE_OPTIONS as $size ) {
			$active = $size === $per_page;
			$html  .= '<button type="button" class="slc-pager__link' . ( $active ? ' is-current' : '' ) . '" data-slc-per="' . (int) $size . '" aria-pressed="' . ( $active ? 'true' : 'false' ) . '">' . esc_html( number_format_i18n( $size ) ) . '</button>';
		}

		$html .= '</div>';
		$html .= '<span class="slc-pager__summary" aria-live="polite">' . esc_html(
			sprintf(
				/* translators: 1: first row number, 2: last row number, 3: total rows. */
				__( '显示 %1$s–%2$s 条 · 共 %3$s 条', 'sakura-imgopt' ),
				number_format_i18n( $from ),
				number_format_i18n( $to ),
				number_format_i18n( $total )
			)
		) . '</span>';
		$html .= '<div class="slc-pager__pages" role="group" aria-label="' . esc_attr__( '分页', 'sakura-imgopt' ) . '">';
		$html .= '<button type="button" class="slc-pager__link" data-slc-page="' . (int) ( $page - 1 ) . '"' . ( $page <= 1 ? ' disabled' : '' ) . ' aria-label="' . esc_attr__( '上一页', 'sakura-imgopt' ) . '">‹</button>';
		$html .= '<span class="slc-pager__link is-current" aria-current="page">' . esc_html( number_format_i18n( $page ) . ' / ' . number_format_i18n( $pages ) ) . '</span>';
		$html .= '<button type="button" class="slc-pager__link" data-slc-page="' . (int) ( $page + 1 ) . '"' . ( $page >= $pages ? ' disabled' : '' ) . ' aria-label="' . esc_attr__( '下一页', 'sakura-imgopt' ) . '">›</button>';
		$html .= '</div>';
		$html .= '</nav>';

		return $html;
	}

	/**
	 * Count non-automatic prizes.
	 *
	 * @param array<string,int> $types Winning rows by prize type.
	 * @return int
	 */
	private static function high_count( array $types ): int {
		$total = 0;

		foreach ( self::HIGH_TYPES as $type ) {
			$total += (int) ( $types[ $type ] ?? 0 );
		}

		return $total;
	}

	/**
	 * Filter chips for the wins view.
	 *
	 * @param array<string,mixed> $stats Build stats.
	 * @return array<int,array{key:string,label:string,count:int}>
	 */
	private static function filter_options( array $stats ): array {
		$types   = is_array( $stats['types'] ?? null ) ? $stats['types'] : array();
		$options = array(
			array(
				'key'   => 'all',
				'label' => __( '全部', 'sakura-imgopt' ),
				'count' => (int) ( $stats['wins'] ?? 0 ),
			),
		);

		if ( (int) ( $stats['high'] ?? 0 ) > 0 ) {
			$options[] = array(
				'key'   => 'high',
				'label' => __( '高价值', 'sakura-imgopt' ),
				'count' => (int) $stats['high'],
			);
		}

		foreach ( array_merge( self::HIGH_TYPES, array( 'points', 'balance' ) ) as $type ) {
			$count = (int) ( $types[ $type ] ?? 0 );

			if ( $count > 0 ) {
				$label = Labels::prize_type_label( $type );

				if ( 'physical' === $type ) {
					$label = __( '实物', 'sakura-imgopt' );
				} elseif ( 'virtual' === $type ) {
					$label = __( '虚拟', 'sakura-imgopt' );
				}

				$options[] = array(
					'key'   => $type,
					'label' => $label,
					'count' => $count,
				);
			}
		}

		return $options;
	}

	/**
	 * "高价值奖品" spotlight shown above the panel.
	 *
	 * @param array<string,mixed> $stats Build stats.
	 * @return array{count:int,pending:int,text:string}
	 */
	private static function spotlight( array $stats ): array {
		$types  = is_array( $stats['types'] ?? null ) ? $stats['types'] : array();
		$parts  = array();
		$count  = self::high_count( $types );
		$labels = array(
			'zib_card_pass' => __( '卡密', 'sakura-imgopt' ),
			'coupon'        => __( '优惠券', 'sakura-imgopt' ),
			'physical'      => __( '实物', 'sakura-imgopt' ),
			'virtual'       => __( '虚拟', 'sakura-imgopt' ),
		);

		foreach ( self::HIGH_TYPES as $type ) {
			$type_count = (int) ( $types[ $type ] ?? 0 );

			if ( $type_count > 0 ) {
				$parts[] = $labels[ $type ] . ' ' . number_format_i18n( $type_count );
			}
		}

		return array(
			'count'   => $count,
			'pending' => (int) ( $stats['pending'] ?? 0 ),
			'text'    => implode( ' · ', $parts ),
		);
	}

	/**
	 * Empty state returned with a filtered page.
	 *
	 * @return string
	 */
	public static function empty_filter_html(): string {
		return '<div class="slc-empty is-compact">'
			. '<span class="slc-empty__art" aria-hidden="true"><i class="fa fa-filter"></i></span>'
			. '<strong>' . esc_html__( '没有符合条件的奖品', 'sakura-imgopt' ) . '</strong>'
			. '<p>' . esc_html__( '换一个奖品类型试试看。', 'sakura-imgopt' ) . '</p>'
			. '</div>';
	}

	/**
	 * Normalize a filter key.
	 *
	 * @param string $filter Filter.
	 * @return string
	 */
	private static function normalize_filter( string $filter ): string {
		$filter = sanitize_key( $filter );

		return in_array( $filter, self::FILTERS, true ) ? $filter : 'all';
	}

	/**
	 * Normalize the per-page choice.
	 *
	 * @param int $per_page Requested page size.
	 * @return int
	 */
	private static function normalize_per_page( int $per_page ): int {
		return in_array( $per_page, self::PER_PAGE_OPTIONS, true ) ? $per_page : self::PER_PAGE;
	}

	/**
	 * Normalize a view key.
	 *
	 * @param string $view View.
	 * @return string
	 */
	private static function normalize_view( string $view ): string {
		$view = sanitize_key( $view );

		return in_array( $view, self::VIEWS, true ) ? $view : 'all';
	}
}
