<?php
/**
 * Front-of-site lottery page state.
 *
 * One builder produces the bootstrap printed into the lottery page shell and
 * the GET /lottery/page response, so the first paint and a REST refresh can
 * never disagree. It is the only place that turns repositories/settings into the
 * camel-free public shape the React island consumes.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Frontend;

use RuntimeException;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Cards;

/**
 * Read model for the lottery front page.
 */
final class State {

	/**
	 * Games in display order.
	 */
	public const GAMES = array( 'wheel', 'scratch', 'dice' );

	/**
	 * Pool games that have a prize list (dice uses the board).
	 */
	public const POOL_GAMES = array( 'wheel', 'scratch' );

	/**
	 * Composition root.
	 *
	 * @var Context
	 */
	private Context $ctx;

	/**
	 * Settings repository.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Store dependencies only.
	 *
	 * @param Context $ctx Context.
	 */
	public function __construct( Context $ctx ) {
		$this->ctx      = $ctx;
		$this->settings = $ctx->settings();
	}

	/**
	 * Build from globals when a real database is available.
	 *
	 * @return self|null
	 */
	public static function from_globals(): ?self {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		return new self( Context::create( $wpdb ) );
	}

	/**
	 * Full page payload.
	 *
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$user_id  = (int) get_current_user_id();
		$activity = $this->activity();
		$games    = $this->enabled_games();
		$usages   = $this->usages( $user_id, $games );
		$prizes   = $this->prizes( $games );

		return array(
			'version'     => defined( 'SAKURA_TOOLS_VERSION' ) ? (string) SAKURA_TOOLS_VERSION : '0',
			// Wall clock the payload was built at, in milliseconds. The island
			// skips its mount-time /config refresh while this is fresh, because a
			// page that was just rendered already carries the same data.
			'served_at'   => (int) round( microtime( true ) * 1000 ),
			'page'        => array(
				// The page template does not print the page title, so a fixed title
				// keeps the intro stable instead of inheriting whichever post is global.
				'title' => __( '幸运游乐场', 'sakura-imgopt' ),
				'width' => $this->page_width(),
			),
			'logged_in'   => $user_id > 0,
			'preview'     => $this->is_preview(),
			'activity'    => $activity,
			'user'        => $this->user( $user_id ),
			'assets'      => $this->assets( $user_id ),
			'usages'      => $usages,
			'total_used'  => array_sum( array_column( $usages, 'total_used' ) ),
			'games'       => $games,
			'game_meta'   => $this->game_meta(),
			'costs'       => $this->costs(),
			'cost_notes'  => $this->cost_notes( $games, $usages ),
			'prizes'      => $prizes,
			'board'       => $this->board( $user_id, $games ),
			'records'     => $this->records( $user_id ),
			'probabilities' => $this->probabilities( $games ),
			'settings'    => $this->public_settings(),
			'strings'     => $this->strings(),
			'rest'        => $this->rest(),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
		);
	}

	/**
	 * Lightweight refresh: auth, activity, assets and usage only.
	 *
	 * @return array<string,mixed>
	 */
	public function config(): array {
		$user_id = (int) get_current_user_id();
		$games   = $this->enabled_games();
		$usages  = $this->usages( $user_id, $games );

		return array(
			'logged_in'  => $user_id > 0,
			'preview'    => $this->is_preview(),
			'activity'   => $this->activity(),
			'page'       => array( 'width' => $this->page_width() ),
			'games'      => $games,
			'assets'     => $this->assets( $user_id ),
			'usages'     => $usages,
			'total_used' => array_sum( array_column( $usages, 'total_used' ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
		);
	}

	/**
	 * Theme layout width used as the page max-width.
	 *
	 * Zibll stores it in `layout_max_width` (1200-2200, default 1250). The
	 * rewrite has no post meta override, so the global option is authoritative.
	 *
	 * @return int
	 */
	public function page_width(): int {
		$width = function_exists( '_pz' ) ? (int) _pz( 'layout_max_width' ) : 0;

		if ( $width < 1200 || $width > 2200 ) {
			$width = 1250;
		}

		return $width;
	}

	/**
	 * Whether the current visitor is an administrator previewing the page.
	 *
	 * @return bool
	 */
	public function is_preview(): bool {
		return current_user_can( 'manage_options' ) && isset( $_GET['zse_lottery_preview'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Effective activity gate, mirroring Draw_Service.
	 *
	 * @return array{open:bool,code:string,message:string}
	 */
	public function activity(): array {
		$state = array( 'open' => false, 'code' => 'open', 'message' => '' );

		if ( '' !== (string) get_option( Schema::ERROR_OPTION, '' ) ) {
			$state = array( 'open' => false, 'code' => 'maintenance', 'message' => __( '抽奖中心正在维护，请稍后再来。', 'sakura-imgopt' ) );
		} elseif ( ! $this->settings->bool( 'lottery_enabled' ) ) {
			$state = array( 'open' => false, 'code' => 'disabled', 'message' => __( '活动暂未开放，请稍后再来。', 'sakura-imgopt' ) );
		} else {
			$now    = (int) strtotime( $this->ctx->clock()->now() );
			$window = $this->settings->window();
			if ( '' !== $window['start'] && $now < (int) strtotime( $window['start'] ) ) {
				$state = array( 'open' => false, 'code' => 'not_started', 'message' => __( '活动尚未开始，请到开放时间再来。', 'sakura-imgopt' ) );
			} elseif ( '' !== $window['end'] && $now > (int) strtotime( $window['end'] ) ) {
				$state = array( 'open' => false, 'code' => 'ended', 'message' => __( '本期活动已结束。', 'sakura-imgopt' ) );
			} else {
				$state['open'] = true;
			}
		}

		// Preview unlocks the UI for administrators without opening it for guests.
		if ( $this->is_preview() ) {
			$state['open'] = true;
		}

		return $state;
	}

	/**
	 * Enabled game keys in display order.
	 *
	 * @return array<int,string>
	 */
	public function enabled_games(): array {
		$games = array();
		foreach ( self::GAMES as $game ) {
			if ( $this->settings->bool( 'lottery_' . $game . '_enabled' ) ) {
				$games[] = $game;
			}
		}

		return $games;
	}

	/**
	 * Per-game daily usage.
	 *
	 * @param int                $user_id User ID.
	 * @param array<int,string>  $games   Games.
	 * @return array<string,array{free_total:int,free_used:int,free_left:int,total_used:int}>
	 */
	public function usages( int $user_id, array $games ): array {
		$free_total = max( 0, $this->settings->int( 'lottery_daily_free_times' ) );
		$out        = array();
		$rows       = array();

		if ( $user_id > 0 && $games ) {
			global $wpdb;
			$table        = $this->ctx->schema()->table( 'daily' );
			$date         = current_time( 'Y-m-d' );
			$placeholders = implode( ',', array_fill( 0, count( $games ), '%s' ) );
			$sql          = "SELECT game,free_used,total_used FROM {$table} WHERE user_id=%d AND usage_date=%s AND game IN ({$placeholders})";
			$rows         = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $user_id, $date ), $games ) ) );
		}

		$by_game = array();
		foreach ( (array) $rows as $row ) {
			$by_game[ (string) $row->game ] = $row;
		}

		foreach ( self::GAMES as $game ) {
			$row       = $by_game[ $game ] ?? null;
			$free_used = $row ? (int) $row->free_used : 0;
			$out[ $game ] = array(
				'free_total' => $free_total,
				'free_used'  => $free_used,
				'free_left'  => max( 0, $free_total - $free_used ),
				'total_used' => $row ? (int) $row->total_used : 0,
			);
		}

		return $out;
	}

	/**
	 * Public user block.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,mixed>
	 */
	private function user( int $user_id ): array {
		if ( $user_id < 1 ) {
			return array( 'id' => 0, 'name' => '', 'avatar' => '', 'greeting' => __( '欢迎来到幸运游乐场', 'sakura-imgopt' ), 'subtitle' => __( '登录后即可参与小游戏', 'sakura-imgopt' ) );
		}

		$user = wp_get_current_user();
		$hour = (int) wp_date( 'G' );

		// Zibll replaces Gravatar through pre_get_avatar, which get_avatar_url()
		// bypasses; call its helper so a local avatar is used first.
		$avatar = '';
		if ( function_exists( 'zib_get_user_avatar_url' ) ) {
			$avatar = (string) zib_get_user_avatar_url( $user_id, 108 );
		} else {
			$avatar = (string) get_avatar_url( $user_id, array( 'size' => 108 ) );
		}
		$fallback = function_exists( 'zib_default_avatar' ) ? (string) zib_default_avatar() : '';
		$time = $hour < 12 ? __( '早上好', 'sakura-imgopt' ) : ( $hour < 18 ? __( '下午好', 'sakura-imgopt' ) : __( '晚上好', 'sakura-imgopt' ) );

		return array(
			'id'              => $user_id,
			'name'            => (string) $user->display_name,
			'avatar'          => $avatar,
			'avatar_fallback' => $fallback,
			'greeting'        => $time . '，' . (string) $user->display_name,
			'subtitle'        => __( '今天也来试试手气吧', 'sakura-imgopt' ),
		);
	}

	/**
	 * Public asset shape for the draw response.
	 *
	 * @param int $user_id User ID.
	 * @return array{points:int,balance:float,available:bool}
	 */
	public function asset_snapshot( int $user_id ): array {
		return $this->assets( $user_id );
	}

	/**
	 * Theme assets (points/balance), fail closed.
	 *
	 * @param int $user_id User ID.
	 * @return array{points:int,balance:float,available:bool}
	 */
	private function assets( int $user_id ): array {
		$assets = $this->ctx->theme_assets();

		$available = method_exists( $assets, 'available' ) ? (bool) $assets->available() : true;

		if ( $user_id < 1 || ! $available ) {
			return array( 'points' => 0, 'balance' => 0.0, 'available' => $available );
		}

		return array(
			'points'    => $assets->points( $user_id ),
			'balance'   => $assets->balance( $user_id ),
			'available' => true,
		);
	}

	/**
	 * Static per-game copy.
	 *
	 * @return array<string,array<string,string>>
	 */
	private function game_meta(): array {
		return array(
			'wheel'   => array(
				'icon'        => 'fa-circle-o-notch',
				'label'       => __( '幸运大转盘', 'sakura-imgopt' ),
				'eyebrow'     => 'LUCKY WHEEL',
				'title'       => __( '幸运大转盘', 'sakura-imgopt' ),
				'description' => __( '每次转动都有机会获得积分、余额、优惠券或活动奖品。', 'sakura-imgopt' ),
			),
			'scratch' => array(
				'icon'        => 'fa-ticket',
				'label'       => __( '刮刮乐', 'sakura-imgopt' ),
				'eyebrow'     => 'SCRATCH CARD',
				'title'       => __( '刮刮乐', 'sakura-imgopt' ),
				'description' => __( '获取卡片后，刮开涂层自动揭晓结果。', 'sakura-imgopt' ),
			),
			'dice'    => array(
				'icon'        => 'fa-cube',
				'label'       => __( '大富翁骰子', 'sakura-imgopt' ),
				'eyebrow'     => 'FORTUNE BOARD',
				'title'       => __( '大富翁骰子', 'sakura-imgopt' ),
				'description' => __( '投骰后按当前棋盘移动；奖励只由落点格子的效果结算。', 'sakura-imgopt' ),
			),
		);
	}

	/**
	 * Effective per-game cost.
	 *
	 * @return array<string,array{type:string,amount:int|float}>
	 */
	private function costs(): array {
		$type = sanitize_key( $this->settings->string( 'lottery_cost_type' ) );
		if ( ! in_array( $type, array( 'points', 'balance', 'none' ), true ) ) {
			$type = 'points';
		}

		$out = array();
		foreach ( self::GAMES as $game ) {
			$amount = max( 0.0, $this->settings->float( 'lottery_' . $game . '_cost' ) );
			if ( 'points' === $type ) {
				$amount = (int) $amount;
			} elseif ( 'balance' === $type ) {
				$amount = round( $amount, 2 );
			} else {
				$amount = 0;
			}
			$out[ $game ] = array( 'type' => $type, 'amount' => $amount );
		}

		return $out;
	}

	/**
	 * Server-rendered cost box copy (label + value) per game.
	 *
	 * @param array<int,string> $games  Enabled games.
	 * @param array<string,array<string,int>> $usages Usage rows.
	 * @return array<string,array{label:string,value:string}>
	 */
	public function cost_notes( array $games, array $usages ): array {
		$costs = $this->costs();
		$out   = array();

		foreach ( self::GAMES as $game ) {
			$usage     = $usages[ $game ] ?? array( 'free_left' => 0 );
			$free_left = (int) $usage['free_left'];
			$cost      = $costs[ $game ];

			if ( $free_left > 0 ) {
				$out[ $game ] = array(
					'label' => __( '今日免费机会', 'sakura-imgopt' ),
					'value' => sprintf(
						/* translators: %d: remaining free draws. */
						__( '%d 次', 'sakura-imgopt' ),
						$free_left
					),
				);
				continue;
			}

			if ( 'none' === $cost['type'] || (float) $cost['amount'] <= 0 ) {
				$out[ $game ] = array( 'label' => __( '本次消耗', 'sakura-imgopt' ), 'value' => __( '免费', 'sakura-imgopt' ) );
				continue;
			}

			$out[ $game ] = array(
				'label' => __( '本次消耗', 'sakura-imgopt' ),
				'value' => 'points' === $cost['type']
					? sprintf(
						/* translators: %s: points amount. */
						__( '%s 积分', 'sakura-imgopt' ),
						number_format_i18n( (float) $cost['amount'] )
					)
					: sprintf(
						/* translators: %s: balance amount. */
						__( '%s 元余额', 'sakura-imgopt' ),
						number_format_i18n( (float) $cost['amount'], 2 )
					),
			);
		}

		return $out;
	}

	/**
	 * Prize data for the three panels and the showcase.
	 *
	 * @param array<int,string> $games Enabled games.
	 * @return array<string,mixed>
	 */
	private function prizes( array $games ): array {
		// One query for every pool game instead of one per game.
		$pool_games = array_values( array_intersect( $games, self::POOL_GAMES ) );
		$sets       = $pool_games ? $this->ctx->prizes()->active_many( $pool_games ) : array();
		$wheel      = $sets['wheel'] ?? array();
		$scratch    = $sets['scratch'] ?? array();

		$slots = array();
		foreach ( $wheel as $row ) {
			$label   = $this->visual_label( $row );
			$slots[] = array(
				'id'        => (int) $row->id,
				'name'      => (string) $row->name,
				'type'      => (string) $row->prize_type,
				'value'     => (float) $row->prize_value,
				'primary'   => $label[0],
				'secondary' => $label[1],
			);
		}

		$categories = array( 'points' => 0, 'balance' => 0, 'other' => 0, 'none' => 0 );
		foreach ( $wheel as $row ) {
			if ( 'points' === $row->prize_type ) {
				++$categories['points'];
			} elseif ( 'balance' === $row->prize_type ) {
				++$categories['balance'];
			} elseif ( 'none' === $row->prize_type ) {
				++$categories['none'];
			} else {
				++$categories['other'];
			}
		}

		$display = array();
		$seen    = array();
		foreach ( array_merge( $wheel, $scratch ) as $row ) {
			if ( count( $display ) >= 6 ) {
				break;
			}
			$key = (int) ( $row->prize_catalog_id ?? 0 );
			if ( $key < 1 ) {
				$key = (string) ( $row->name ?? '' ) . '|' . (string) ( $row->prize_type ?? '' );
			}
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$display[] = array(
				'name'       => (string) $row->name,
				'type'       => (string) $row->prize_type,
				'type_label' => $this->prize_type_label( (string) $row->prize_type ),
				'image'      => (string) ( $row->image_url ?? '' ),
				'stock'      => Cards::is_prize( (string) $row->prize_type )
					? sprintf(
						/* translators: %d: remaining card passwords. */
						__( '当前可发 %d 份', 'sakura-imgopt' ),
						max( 0, (int) ( $row->effective_stock_remaining ?? 0 ) )
					)
					: '',
			);
		}

		return array(
			'wheel'   => array(
				'slots'      => $slots,
				'count'      => count( $slots ),
				'categories' => $categories,
			),
			'scratch' => array( 'count' => count( $scratch ) ),
			'display' => $display,
		);
	}

	/**
	 * Two-line label for one wheel slot.
	 *
	 * @param object $prize Prize row.
	 * @return array{0:string,1:string}
	 */
	private function visual_label( object $prize ): array {
		if ( 'points' === $prize->prize_type ) {
			return array( '+' . (int) $prize->prize_value, __( '积分', 'sakura-imgopt' ) );
		}
		if ( 'balance' === $prize->prize_type ) {
			return array( '¥' . (float) $prize->prize_value, __( '余额', 'sakura-imgopt' ) );
		}
		if ( 'none' === $prize->prize_type ) {
			return array( __( '谢谢', 'sakura-imgopt' ), __( '参与', 'sakura-imgopt' ) );
		}

		return array( mb_substr( (string) $prize->name, 0, 6 ), $this->prize_type_label( (string) $prize->prize_type ) );
	}

	/**
	 * Dice board state for the current visitor.
	 *
	 * @param int               $user_id User ID.
	 * @param array<int,string> $games   Enabled games.
	 * @return array<string,mixed>
	 */
	private function board( int $user_id, array $games ): array {
		$data  = $this->ctx->board_service()->data();
		$board = is_array( $data['board'] ?? null ) ? $data['board'] : null;
		$rules = is_array( $board['rules'] ?? null ) ? $board['rules'] : array();
		$tiles = array();
		$state = array( 'board_id' => 0, 'position' => 0, 'laps' => 0 );

		if ( $user_id > 0 ) {
			try {
				$state = $this->ctx->board()->state( $user_id );
			} catch ( RuntimeException $exception ) {
				$state = array( 'board_id' => 0, 'position' => 0, 'laps' => 0 );
			}
		}

		$board_id   = $board ? (int) $board['id'] : 0;
		$count      = $board ? max( 2, (int) $board['tile_count'] ) : 0;
		$position   = $board_id > 0 && (int) $state['board_id'] === $board_id ? (int) $state['position'] : 0;
		$position   = $count > 0 ? ( ( $position % $count ) + $count ) % $count : 0;

		foreach ( (array) ( $data['tiles'] ?? array() ) as $tile ) {
			$index  = (int) ( $tile['index'] ?? 0 );
			$effect = sanitize_key( (string) ( $tile['effect_type'] ?? 'empty' ) );
			$tiles[] = array(
				'index'   => $index,
				'name'    => (string) ( $tile['name'] ?? __( '棋盘格', 'sakura-imgopt' ) ),
				'effect'  => $effect,
				'hint'    => $this->board_hint( $effect, is_array( $tile['effect_params'] ?? null ) ? $tile['effect_params'] : array() ),
				'current' => $index === $position,
			);
		}

		$appearance = is_array( $rules['appearance'] ?? null ) ? $rules['appearance'] : array();
		$animation  = is_array( $rules['animation'] ?? null ) ? $rules['animation'] : array();
		$available  = $board_id > 0 && count( $tiles ) >= 2;

		return array(
			'available'   => $available,
			'message'     => $available ? '' : __( '骰子棋盘尚未就绪，请管理员先在「骰子棋盘」保存一套有效配置。', 'sakura-imgopt' ),
			'board_id'    => $board_id,
			'tile_count'  => $count,
			'tiles'       => $tiles,
			'position'    => $position,
			'laps'        => (int) $state['laps'],
			'theme'       => sanitize_key( (string) ( $appearance['theme'] ?? 'neutral' ) ),
			'radius'      => sanitize_key( (string) ( $appearance['radius'] ?? 'medium' ) ),
			'motion'      => sanitize_key( (string) ( $animation['style'] ?? 'subtle' ) ),
			'accent'      => sanitize_hex_color( (string) ( $appearance['accent'] ?? '#c7335b' ) ) ?: '#c7335b',
			'arrangement' => in_array( (string) ( $appearance['arrangement'] ?? 'z' ), array( 's', 'spiral' ), true ) ? (string) $appearance['arrangement'] : 'z',
			'duration'    => max( 100, min( 1200, (int) ( $animation['duration'] ?? 300 ) ) ),
			'games'       => $games,
		);
	}

	/**
	 * Visible hint for one board tile.
	 *
	 * @param string              $effect Effect type.
	 * @param array<string,mixed> $params Effect params.
	 * @return string
	 */
	private function board_hint( string $effect, array $params ): string {
		if ( 'start' === $effect ) {
			return __( '开始旅程', 'sakura-imgopt' );
		}
		if ( 'reward_points' === $effect ) {
			return '+' . absint( $params['value'] ?? 0 ) . ' ' . __( '积分', 'sakura-imgopt' );
		}
		if ( 'reward_balance' === $effect ) {
			return '+' . number_format_i18n( (float) ( $params['value'] ?? 0 ), 2 ) . ' ' . __( '元', 'sakura-imgopt' );
		}
		if ( 'move' === $effect ) {
			$delta = (int) ( $params['delta'] ?? 0 );
			return $delta >= 0
				? sprintf( /* translators: %d: steps forward. */ __( '前进 %d 格', 'sakura-imgopt' ), $delta )
				: sprintf( /* translators: %d: steps back. */ __( '后退 %d 格', 'sakura-imgopt' ), abs( $delta ) );
		}
		if ( 'teleport' === $effect ) {
			return sprintf( /* translators: %d: target cell. */ __( '至 %d 格', 'sakura-imgopt' ), absint( $params['target'] ?? 0 ) );
		}

		return __( '无事件', 'sakura-imgopt' );
	}

	/**
	 * Recent wins for the current visitor.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,mixed>
	 */
	private function records( int $user_id ): array {
		$items = array();
		$total = 0;

		if ( $user_id > 0 ) {
			$result = $this->ctx->requests()->recent_for_user( $user_id, 1, 4 );
			$total  = (int) $result['total'];
			foreach ( (array) $result['items'] as $row ) {
				$items[] = $this->record_row( $row );
			}
		}

		$view_url = '';
		if ( function_exists( 'zib_get_user_center_url' ) ) {
			$view_url = (string) zib_get_user_center_url( Center::TAB );
		} else {
			$slug     = function_exists( '_pz' ) ? trim( (string) _pz( 'user_center_rewrite_slug', 'user' ), '/' ) : 'user';
			$view_url = home_url( '/' . ( '' !== $slug ? $slug : 'user' ) . '/' . Center::TAB . '/' );
		}

		return array(
			'items'    => $items,
			'total'    => $total,
			'view_url' => $view_url,
		);
	}

	/**
	 * Format one request row for the records table.
	 *
	 * @param object $row Request row.
	 * @return array<string,mixed>
	 */
	public function record_row( object $row ): array {
		return array(
			'id'         => (int) $row->id,
			'time'       => (string) mysql2date( 'm-d H:i', (string) $row->created_at ),
			'game'       => (string) $row->game,
			'game_label' => $this->game_label( (string) $row->game ),
			'prize'      => 'none' === (string) $row->prize_type && (float) $row->prize_value > 0
				? __( '谢谢参与', 'sakura-imgopt' )
				: ( '' !== (string) $row->prize_name ? (string) $row->prize_name : __( '谢谢参与', 'sakura-imgopt' ) ),
			'status'     => $this->status_label( (string) $row->prize_type, (float) $row->prize_value, (string) $row->award_status ),
		);
	}

	/**
	 * Public probabilities of the active snapshot, per pool game.
	 *
	 * @param array<int,string> $games Enabled games.
	 * @return array<string,array<int,array{name:string,percent:string}>>
	 */
	private function probabilities( array $games ): array {
		$snapshot = $this->ctx->snapshots()->current();
		$raw      = $snapshot ? json_decode( (string) ( $snapshot->public_probability_json ?? '{}' ), true ) : array();
		$out      = array();

		foreach ( self::POOL_GAMES as $game ) {
			if ( ! in_array( $game, $games, true ) || ! is_array( $raw[ $game ]['items'] ?? null ) ) {
				continue;
			}

			$rows = array();
			foreach ( (array) $raw[ $game ]['items'] as $item ) {
				$rows[] = array(
					'name'    => (string) ( $item['name'] ?? __( '奖品', 'sakura-imgopt' ) ),
					'percent' => number_format_i18n( (float) ( $item['rate'] ?? 0 ) * 100, 2 ) . '%',
				);
			}
			$out[ $game ] = $rows;
		}

		return $out;
	}

	/**
	 * Animation and copy settings the island reads.
	 *
	 * @return array<string,mixed>
	 */
	private function public_settings(): array {
		$animation = array(
			'enabled'            => $this->settings->bool( 'lottery_animation_enabled' ),
			'respectReducedMotion' => $this->settings->bool( 'lottery_respect_reduced_motion' ),
			'showSkip'           => $this->settings->bool( 'lottery_show_skip_animation' ),
			'blurBehavior'       => $this->settings->string( 'lottery_blur_animation_behavior' ),
			'fallbackTimeout'    => $this->settings->int( 'lottery_animation_fallback_timeout' ),
			'wheelStyle'         => $this->settings->string( 'lottery_wheel_animation_style' ),
			'wheelDuration'      => $this->settings->int( 'lottery_wheel_animation_duration' ),
			'wheelRotations'     => $this->settings->int( 'lottery_wheel_rotations' ),
			'wheelBounce'        => $this->settings->bool( 'lottery_wheel_bounce' ),
			'scratchStyle'       => $this->settings->string( 'lottery_scratch_animation_style' ),
			'scratchDuration'    => $this->settings->int( 'lottery_scratch_animation_duration' ),
			'scratchAutoReveal'  => $this->settings->int( 'lottery_scratch_auto_reveal_time' ),
			'scratchDirectReveal' => $this->settings->bool( 'lottery_scratch_direct_reveal' ),
			'scratchRevealRatio' => max( 10, min( 90, $this->settings->int( 'lottery_scratch_reveal_percent' ) ) ) / 100,
			'diceDuration'       => $this->settings->int( 'lottery_dice_roll_duration' ),
			'diceStepDuration'   => $this->settings->int( 'lottery_dice_step_duration' ),
			'diceMinStepDuration' => $this->settings->int( 'lottery_dice_min_step_duration' ),
			'diceMaxMoveDuration' => $this->settings->int( 'lottery_dice_max_move_duration' ),
			'diceCompressAfter'  => $this->settings->int( 'lottery_dice_compress_after' ),
			'diceJumpStyle'      => $this->settings->string( 'lottery_dice_jump_style' ),
		);

		$rules = trim( $this->settings->string( 'lottery_rules' ) );
		if ( '' === $rules ) {
			$rules = __( '每种玩法每天都有免费机会；免费次数用完后，将按页面所示消耗积分或余额。中奖结果以服务器记录为准。', 'sakura-imgopt' );
		}

		return array(
			'animation'            => $animation,
			'scratch_reveal_percent' => max( 10, min( 90, $this->settings->int( 'lottery_scratch_reveal_percent' ) ) ),
			'notice'               => $this->settings->string( 'lottery_notice' ),
			'rules_html'           => wp_kses_post( wpautop( $rules ) ),
		);
	}

	/**
	 * Visitor-facing copy used by the island when the payload has no value.
	 *
	 * @return array<string,string>
	 */
	private function strings(): array {
		return array(
			'resetNote'       => __( '每日 00:00 重置免费次数', 'sakura-imgopt' ),
			'previewNotice'   => __( '管理员预览模式：页面不会执行真实抽奖、扣除或发奖。', 'sakura-imgopt' ),
			'closedNotice'    => __( '活动暂未开放。页面与历史记录仍可查看，开放时间以站内通知为准。', 'sakura-imgopt' ),
			'loginPrompt'     => __( '登录后即可参与小游戏', 'sakura-imgopt' ),
			'assetPoints'     => __( '当前积分', 'sakura-imgopt' ),
			'assetBalance'    => __( '账户余额', 'sakura-imgopt' ),
			'todayUsed'       => __( '今日已参与', 'sakura-imgopt' ),
			'freeLeft'        => __( '当前玩法剩余', 'sakura-imgopt' ),
			'unitPoints'      => __( '积分', 'sakura-imgopt' ),
			'unitYuan'        => __( '元', 'sakura-imgopt' ),
			'unitTimes'       => __( '次', 'sakura-imgopt' ),
			'draw'            => __( '立即抽奖', 'sakura-imgopt' ),
			'drawDice'        => __( '投掷骰子', 'sakura-imgopt' ),
			'drawScratch'     => __( '获取刮刮卡', 'sakura-imgopt' ),
			'revealScratch'   => __( '直接揭晓', 'sakura-imgopt' ),
			// {s} is the remaining whole seconds; the island fills it in every tick.
			'revealScratchCountdown' => __( '揭晓倒计时 {s} 秒', 'sakura-imgopt' ),
			// {p} reveal ratio, {t} countdown length. The island picks one by setting.
			'scratchHintAuto' => __( '获取刮刮卡后，刮出奖品文字即揭晓（文字面积 {p}%）；{t} 秒倒计时结束也会自动揭晓。', 'sakura-imgopt' ),
			'scratchHintManual' => __( '获取刮刮卡后，刮出奖品文字即揭晓（文字面积 {p}%）。', 'sakura-imgopt' ),
			'skip'            => __( '跳过动画', 'sakura-imgopt' ),
			'scratchHead'     => __( 'NBoke 幸运刮刮卡', 'sakura-imgopt' ),
			'scratchTicket'   => 'LUCKY TICKET',
			'scratchResult'   => __( '本张奖品', 'sakura-imgopt' ),
			'scratchWaiting'  => __( '等待抽取', 'sakura-imgopt' ),
			'remaining'       => __( '今日剩余', 'sakura-imgopt' ),
			'possible'        => __( '可能奖品', 'sakura-imgopt' ),
			'position'        => __( '当前位置', 'sakura-imgopt' ),
			'laps'            => __( '已完成圈数', 'sakura-imgopt' ),
			'currentBoard'    => __( '当前棋盘', 'sakura-imgopt' ),
			'cell'            => __( '格子', 'sakura-imgopt' ),
			'boardConfig'     => __( '格配置', 'sakura-imgopt' ),
			'poolOverview'    => __( '今日奖池概览', 'sakura-imgopt' ),
			'poolPoints'      => __( '积分奖励', 'sakura-imgopt' ),
			'poolBalance'     => __( '余额奖励', 'sakura-imgopt' ),
			'poolOther'       => __( '实物 / 权益', 'sakura-imgopt' ),
			'poolNone'        => __( '参与奖', 'sakura-imgopt' ),
			'unitItems'       => __( '项', 'sakura-imgopt' ),
			'safetyTip'       => __( '扇区按当前奖品等分展示，不代表实际概率；开奖结果以服务端记录为准。', 'sakura-imgopt' ),
			'wheelAll'        => __( '查看全部奖品', 'sakura-imgopt' ),
			'recordsTitle'    => __( '我的中奖记录', 'sakura-imgopt' ),
			'viewAll'         => __( '查看全部 ›', 'sakura-imgopt' ),
			'recordsLogin'    => __( '登录后查看你的抽奖记录。', 'sakura-imgopt' ),
			'recordsEmpty'    => __( '暂无抽奖记录，第一份好运还在路上。', 'sakura-imgopt' ),
			'time'            => __( '时间', 'sakura-imgopt' ),
			'game'            => __( '玩法', 'sakura-imgopt' ),
			'prize'           => __( '奖品', 'sakura-imgopt' ),
			'status'          => __( '状态', 'sakura-imgopt' ),
			'rulesTitle'      => __( '活动规则', 'sakura-imgopt' ),
			'showcaseTitle'   => __( '本期独立奖池展示', 'sakura-imgopt' ),
			'showcaseHint'    => __( '转盘与刮刮乐奖池由管理员维护', 'sakura-imgopt' ),
			'showcaseEmpty'   => __( '奖池尚未配置。', 'sakura-imgopt' ),
			'probabilityTitle' => __( '实时有效概率', 'sakura-imgopt' ),
			'probabilityHint' => __( '按当前有效库存重新计算', 'sakura-imgopt' ),
			'probabilityEmpty' => __( '暂无有效奖品', 'sakura-imgopt' ),
			'probabilityNote' => __( '权重配置来自当前发布快照；卡密与优惠码同时受插件投放额度和子比主题实时库存约束，按两者最小值判定是否有效。', 'sakura-imgopt' ),
			'dialogTitle'     => __( '抽奖结果', 'sakura-imgopt' ),
			'dialogNoneTitle' => __( '再接再厉', 'sakura-imgopt' ),
			'dialogNoneEndTitle' => __( '已抵达终点', 'sakura-imgopt' ),
			'dialogKnow'      => __( '知道了', 'sakura-imgopt' ),
			'dialogClose'     => __( '关闭', 'sakura-imgopt' ),
			'noneMessage'     => __( '这次与奖品擦肩而过，明天也还有机会。', 'sakura-imgopt' ),
			'noneEndMessage'  => __( '本轮已经完成，棋子正在自动归位起点。', 'sakura-imgopt' ),
			'endMessage'      => __( '终点奖励已自动领取，棋子正在自动归位起点。', 'sakura-imgopt' ),
			'recordedMessage' => __( '结果已经记录到你的账号。', 'sakura-imgopt' ),
			'claimTitle'      => __( '填写领取信息', 'sakura-imgopt' ),
			'claimName'       => __( '收件人', 'sakura-imgopt' ),
			'claimPhone'      => __( '联系电话', 'sakura-imgopt' ),
			'claimAddress'    => __( '详细收货地址', 'sakura-imgopt' ),
			'claimSubmit'     => __( '提交领取信息', 'sakura-imgopt' ),
			'claimSuccess'    => __( '领取信息已提交。', 'sakura-imgopt' ),
			'claimVirtualTitle'   => __( '填写接收信息', 'sakura-imgopt' ),
			'claimAccount'        => __( '接收账号', 'sakura-imgopt' ),
			'claimAccountHint'    => __( 'QQ / 邮箱 / 平台账号，用于发放虚拟奖品', 'sakura-imgopt' ),
			'claimNote'           => __( '补充说明（可选）', 'sakura-imgopt' ),
			'claimNoteHint'       => __( '例如：加好友时请备注用户名', 'sakura-imgopt' ),
			'claimVirtualSubmit'  => __( '提交接收信息', 'sakura-imgopt' ),
			'claimVirtualSuccess' => __( '接收信息已提交。', 'sakura-imgopt' ),
			'claimNeedLogin'  => __( '请先登录后再领取。', 'sakura-imgopt' ),
			'networkFailed'   => __( '网络请求失败，请稍后重试。', 'sakura-imgopt' ),
			'requestFailed'   => __( '抽奖失败，请稍后再试。', 'sakura-imgopt' ),
			'loading'         => __( '正在抽奖…', 'sakura-imgopt' ),
			'revealing'       => __( '正在揭晓…', 'sakura-imgopt' ),
			'notEnough'       => __( '积分或余额不足，无法继续。', 'sakura-imgopt' ),
			'needLogin'       => __( '请先登录后再抽奖。', 'sakura-imgopt' ),
			'gameOff'         => __( '该玩法暂未开放。', 'sakura-imgopt' ),
			'rngTitle'        => __( '随机凭证', 'sakura-imgopt' ),
			'rngVerified'     => __( '已校验服务端随机凭证', 'sakura-imgopt' ),
			'rngRoll'         => __( '掷出点数', 'sakura-imgopt' ),
			'rngTotal'        => __( '总权重', 'sakura-imgopt' ),
			'codeLabel'       => __( '兑换码', 'sakura-imgopt' ),
			'prizeTypeNone'   => __( '参与奖', 'sakura-imgopt' ),
			'prizeTypePoints' => __( '积分奖励', 'sakura-imgopt' ),
			'prizeTypeBalance' => __( '余额奖励', 'sakura-imgopt' ),
			'prizeTypeCard'   => __( '卡密 / 优惠码', 'sakura-imgopt' ),
			'prizeTypeVirtual' => __( '虚拟奖品', 'sakura-imgopt' ),
			'prizeTypePhysical' => __( '实物奖品', 'sakura-imgopt' ),
		);
	}

	/**
	 * REST base data. No URL is assembled in JavaScript.
	 *
	 * @return array<string,string>
	 */
	private function rest(): array {
		$base = rest_url( 'sakura-tools/v1/lottery' );

		return array(
			'url'     => esc_url_raw( $base ),
			'page'    => esc_url_raw( $base . '/page' ),
			'config'  => esc_url_raw( $base . '/config' ),
			'draw'    => esc_url_raw( $base . '/draw' ),
			'claim'   => esc_url_raw( $base . '/claim' ),
			'records' => esc_url_raw( $base . '/records' ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
		);
	}

	/**
	 * Public game label.
	 *
	 * @param string $game Game key.
	 * @return string
	 */
	public function game_label( string $game ): string {
		return Labels::game_label( $game );
	}

	/**
	 * Public prize-type label.
	 *
	 * @param string $type Prize type.
	 * @return string
	 */
	public function prize_type_label( string $type ): string {
		return Labels::prize_type_label( $type );
	}

	/**
	 * Visitor-facing status for one request row.
	 *
	 * @param string $prize_type  Prize type.
	 * @param float  $prize_value Prize value.
	 * @param string $award_status Stored award status.
	 * @return string
	 */
	public function status_label( string $prize_type, float $prize_value, string $award_status ): string {
		return Labels::status_label( $prize_type, $prize_value, $award_status );
	}
}
