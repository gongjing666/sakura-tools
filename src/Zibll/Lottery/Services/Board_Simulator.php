<?php
/**
 * Pure dice-board geometry, effects, simulation and hash.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use InvalidArgumentException;
use RuntimeException;
use WP_Error;

/**
 * Pure port of ZSE_Lottery_Board: no database, no options, no hooks.
 *
 * Every method is deterministic except simulate(), which accepts an optional
 * dice callable; production passes null and uses random_int(1, 6).
 */
final class Board_Simulator {

	/**
	 * Inclusive tile bounds.
	 */
	public const MIN_TILES = 2;
	public const MAX_TILES = 48;

	/**
	 * Effect allowlist.
	 */
	public const EFFECTS = array( 'start', 'empty', 'reward_points', 'reward_balance', 'move', 'teleport' );

	/**
	 * Hash format and event ceilings carried over from 2.66.1.
	 */
	public const HASH_FORMAT = 'zse-board-v2';
	public const MAX_EVENTS  = 8;
	public const EVENT_CEILING = 64;

	/**
	 * Landing position normalized before every roll.
	 *
	 * @param int $position   0-based position.
	 * @param int $tile_count Tile count.
	 * @return int
	 */
	public function normalize_position( int $position, int $tile_count ): int {
		$tile_count = max( 1, $tile_count );
		$position   = max( 0, $position );
		$finish     = $tile_count - 1;

		return $finish > 0 && $position < $finish ? $position : 0;
	}

	/**
	 * Next position and whether the finish was reached this roll.
	 *
	 * @param int $position   Current position.
	 * @param int $dice_value 1-6.
	 * @param int $tile_count Tile count.
	 * @return array{position:int,laps:int,reached_end:bool}
	 */
	public function move( int $position, int $dice_value, int $tile_count ): array {
		$tile_count = max( 1, $tile_count );
		$position   = max( 0, $position );
		$dice_value = max( 1, $dice_value );

		$finish      = $tile_count - 1;
		$next        = $position + $dice_value;
		$reached_end = $position < $finish && $next >= $finish;
		$position    = $reached_end ? $finish : min( $next, $finish );

		return array(
			'position'    => $position,
			'laps'        => $reached_end ? 1 : 0,
			'reached_end' => $reached_end,
		);
	}

	/**
	 * Resolve the landing tile and follow move/teleport effects.
	 *
	 * A move or teleport now lands on its destination and lets that tile's
	 * effect fire too (the destination reward is the common case); the visited
	 * set and event ceiling stop loops.
	 *
	 * @param int                            $position   Landed tile index.
	 * @param array<int,array<string,mixed>> $tiles      Tiles keyed by index.
	 * @param int                            $tile_count Tile count.
	 * @return array{final_position:int,laps:int,events:array<int,array<string,mixed>>}|WP_Error
	 */
	public function resolve_effects( int $position, array $tiles, int $tile_count ) {
		$events     = array();
		$current    = $position;
		$laps_added = 0;
		$visited    = array();
		$tile_count = max( 1, $tile_count );

		for ( $step = 0; $step < self::EVENT_CEILING; ++$step ) {
			if ( count( $events ) >= self::MAX_EVENTS ) {
				break;
			}

			$tile = $tiles[ $current ] ?? null;
			if ( ! $tile ) {
				break;
			}

			$effect = strtolower( trim( (string) ( $tile['effect_type'] ?? '' ) ) );
			$params = is_array( $tile['effect_params'] ?? null ) ? $tile['effect_params'] : array();
			if ( ! in_array( $effect, self::EFFECTS, true ) ) {
				break;
			}

			$event = $this->dispatch_effect( $effect, $params );
			if ( is_wp_error( $event ) ) {
				return $event;
			}

			$event['tile_index'] = $current;
			$event['tile_name']  = (string) ( $tile['name'] ?? '' );
			$events[]            = $event;

			if ( 'move' === $event['type'] ) {
				$delta = max( -$tile_count + 1, min( $tile_count - 1, (int) ( $event['payload']['delta'] ?? 0 ) ) );
				$next  = ( $current + $delta + $tile_count ) % $tile_count;
				if ( $delta > 0 && $current + $delta >= $tile_count ) {
					++$laps_added;
				}
				$cycle     = in_array( $next, $visited, true );
				$visited[] = $next;
				if ( $cycle ) {
					break;
				}
				$events[ count( $events ) - 1 ]['position'] = $next;
				$current = $next;
				continue;
			}

			if ( 'teleport' === $event['type'] ) {
				$target    = max( 0, min( $tile_count - 1, (int) ( $event['payload']['target'] ?? 0 ) ) );
				$cycle     = in_array( $target, $visited, true );
				$visited[] = $target;
				if ( $cycle ) {
					break;
				}
				$events[ count( $events ) - 1 ]['position'] = $target;
				$current = $target;
				continue;
			}

			break;
		}

		return array(
			'final_position' => $current,
			'laps'           => $laps_added,
			'events'         => $events,
		);
	}

	/**
	 * Replay a board and report average payout and landing histogram.
	 *
	 * @param array<int,array<string,mixed>> $tiles Tiles.
	 * @param int                            $rolls Rolls.
	 * @param callable|null                  $dice  Deterministic dice source for tests.
	 * @return array{rolls:int,points:float,balance:float,tiles:array<int,int>}
	 * @throws InvalidArgumentException When inputs are unusable.
	 * @throws RuntimeException When an effect cannot be resolved.
	 */
	public function simulate( array $tiles, int $rolls, ?callable $dice = null ): array {
		$tile_count = count( $tiles );
		if ( $tile_count < self::MIN_TILES || $rolls < 1 ) {
			throw new InvalidArgumentException( __( '骰子棋盘仿真参数无效。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Visitor-facing message; callers convert it to a WP_Error.
		}

		$position = 0;
		$points   = 0;
		$balance  = 0.0;
		$hits     = array();

		for ( $i = 0; $i < $rolls; $i++ ) {
			$position = $this->normalize_position( $position, $tile_count );
			$value    = $dice ? (int) $dice( $i ) : random_int( 1, 6 );
			$moved    = $this->move( $position, max( 1, $value ), $tile_count );
			$resolved = $this->resolve_effects( $moved['position'], $tiles, $tile_count );
			if ( is_wp_error( $resolved ) ) {
				throw new RuntimeException( __( '棋盘仿真无法解析格子效果。', 'sakura-imgopt' ) . ' ' . $resolved->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Visitor-facing message; callers convert it to a WP_Error.
			}

			$index          = (int) $moved['position'];
			$hits[ $index ] = ( $hits[ $index ] ?? 0 ) + 1;

			foreach ( $resolved['events'] as $event ) {
				$type    = (string) ( $event['type'] ?? '' );
				$payload = is_array( $event['payload'] ?? null ) ? $event['payload'] : array();
				if ( 'reward_points' === $type ) {
					$points += max( 0, (int) ( $payload['value'] ?? 0 ) );
				} elseif ( 'reward_balance' === $type ) {
					$balance += max( 0.0, (float) ( $payload['value'] ?? 0 ) );
				}
			}

			$position = ! empty( $moved['reached_end'] ) ? 0 : (int) $resolved['final_position'];
		}

		return array(
			'rolls'   => $rolls,
			'points'  => $points / $rolls,
			'balance' => $balance / $rolls,
			'tiles'   => $hits,
		);
	}

	/**
	 * Validate a full tile set before publication.
	 *
	 * @param array<int,array<string,mixed>> $tiles Tiles.
	 * @return true|WP_Error
	 */
	public function validate( array $tiles ) {
		$count = count( $tiles );
		if ( $count < self::MIN_TILES ) {
			return new WP_Error( 'board_tiles_too_few', __( '棋盘至少需要 2 个格子。', 'sakura-imgopt' ) );
		}
		if ( $count > self::MAX_TILES ) {
			return new WP_Error( 'board_tiles_too_many', __( '棋盘最多 48 个格子。', 'sakura-imgopt' ) );
		}

		foreach ( $tiles as $index => $tile ) {
			if ( ! is_int( $index ) ) {
				return new WP_Error( 'board_tile_key_invalid', __( '格子索引必须是整数。', 'sakura-imgopt' ) );
			}

			$effect = strtolower( trim( (string) ( $tile['effect_type'] ?? '' ) ) );
			if ( ! in_array( $effect, self::EFFECTS, true ) ) {
				return new WP_Error( 'board_tile_effect_invalid', __( '格子效果类型无效。', 'sakura-imgopt' ), array( 'tile_index' => $index ) );
			}

			$params = is_array( $tile['effect_params'] ?? null ) ? $tile['effect_params'] : array();

			if ( 0 === $index && 'start' !== $effect ) {
				return new WP_Error( 'board_first_tile_not_start', __( '第 0 格必须是起点。', 'sakura-imgopt' ), array( 'tile_index' => $index ) );
			}
			if ( 0 !== $index && 'start' === $effect ) {
				return new WP_Error( 'board_start_position_invalid', __( '只有第 0 格可以是起点。', 'sakura-imgopt' ), array( 'tile_index' => $index ) );
			}
			if ( 'reward_points' === $effect ) {
				$value = max( 0, (int) ( $params['value'] ?? 0 ) );
				if ( $value <= 0 || $value > 100000000 ) {
					return new WP_Error( 'board_reward_points_invalid', __( '积分奖励值无效。', 'sakura-imgopt' ), array( 'tile_index' => $index ) );
				}
			}
			if ( 'reward_balance' === $effect ) {
				$value = round( (float) ( $params['value'] ?? 0 ), 2 );
				if ( $value <= 0.0 || $value > 100000000.00 ) {
					return new WP_Error( 'board_reward_balance_invalid', __( '余额奖励值无效。', 'sakura-imgopt' ), array( 'tile_index' => $index ) );
				}
			}
			if ( 'move' === $effect && 0 === (int) ( $params['delta'] ?? 1 ) ) {
				return new WP_Error( 'board_move_delta_zero', __( '移动步数不能为零。', 'sakura-imgopt' ), array( 'tile_index' => $index ) );
			}
			if ( 'teleport' === $effect ) {
				$target = (int) ( $params['target'] ?? 0 );
				if ( $target < 0 || $target >= $count ) {
					return new WP_Error( 'board_teleport_range', __( '传送目标超出棋盘范围。', 'sakura-imgopt' ), array( 'tile_index' => $index ) );
				}
			}
		}

		return true;
	}

	/**
	 * Rules-bound board digest (legacy-compatible).
	 *
	 * @param array<int,array<string,mixed>> $tiles Tiles.
	 * @param array<string,mixed>            $rules Rules.
	 * @return string
	 */
	public function snapshot_hash( array $tiles, array $rules = array() ): string {
		$payload = array(
			'format' => self::HASH_FORMAT,
			'tiles'  => $this->normalized_tiles( $tiles ),
			'rules'  => $this->normalize_hash_value( $rules ),
		);

		return hash( 'sha256', $this->encode( $payload ) );
	}

	/**
	 * Dispatch one effect.
	 *
	 * @param string              $effect Effect key.
	 * @param array<string,mixed> $params Parameters.
	 * @return array{type:string,payload:array<string,mixed>}|WP_Error
	 */
	private function dispatch_effect( string $effect, array $params ) {
		switch ( $effect ) {
			case 'start':
			case 'empty':
				return array( 'type' => $effect, 'payload' => array() );
			case 'reward_points':
				$value = max( 1, min( 100000000, (int) ( $params['value'] ?? 0 ) ) );
				return array( 'type' => $effect, 'payload' => array( 'value' => $value ) );
			case 'reward_balance':
				$value = max( 0.01, min( 100000000.00, round( (float) ( $params['value'] ?? 0 ), 2 ) ) );
				return array( 'type' => $effect, 'payload' => array( 'value' => $value ) );
			case 'move':
				$delta = (int) ( $params['delta'] ?? 1 );
				if ( 0 === $delta ) {
					return new WP_Error( 'board_effect_invalid_move', __( '移动步数不能为零。', 'sakura-imgopt' ) );
				}
				return array( 'type' => $effect, 'payload' => array( 'delta' => $delta ) );
			case 'teleport':
				$target = (int) ( $params['target'] ?? 0 );
				if ( $target < 0 ) {
					return new WP_Error( 'board_effect_invalid_teleport', __( '目标格无效。', 'sakura-imgopt' ) );
				}
				return array( 'type' => $effect, 'payload' => array( 'target' => $target ) );
			default:
				return new WP_Error( 'board_effect_unknown', __( '未知棋盘效果。', 'sakura-imgopt' ) );
		}
	}

	/**
	 * Canonical tile form used by the hash.
	 *
	 * @param array<int,array<string,mixed>> $tiles Tiles.
	 * @return array<int,array<string,mixed>>
	 */
	private function normalized_tiles( array $tiles ): array {
		ksort( $tiles );
		$normalized = array();
		foreach ( $tiles as $index => $tile ) {
			$params               = is_array( $tile['effect_params'] ?? null ) ? $tile['effect_params'] : array();
			$normalized[ $index ] = array(
				'name'          => (string) ( $tile['name'] ?? '' ),
				'effect_type'   => (string) ( $tile['effect_type'] ?? 'empty' ),
				'effect_params' => (object) $this->normalize_hash_value( $params ),
			);
		}

		return $normalized;
	}

	/**
	 * Recursively sort associative arrays for stable JSON.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private function normalize_hash_value( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$is_list = array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! $is_list ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = $this->normalize_hash_value( $item );
		}

		return $value;
	}

	/**
	 * JSON encode with the legacy flags, independent of wp_json_encode availability.
	 *
	 * @param array<string,mixed> $payload Payload.
	 * @return string
	 */
	private function encode( array $payload ): string {
		$json = function_exists( 'wp_json_encode' )
			? wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES )
			: json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		return is_string( $json ) ? $json : '{}';
	}
}
