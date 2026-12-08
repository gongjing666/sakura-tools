<?php
/**
 * Dice board reads, saves and simulation.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use RuntimeException;
use Throwable;
use WP_Error;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Board;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Pools;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Transaction;

/**
 * Validates and persists the dice board; simulation never writes.
 */
final class Board_Service {

	/**
	 * Board key used by the new module.
	 */
	public const BOARD_KEY = 'main';

	/**
	 * Object cache group for the board read model.
	 */
	public const CACHE_GROUP = 'sakura_lottery';

	/**
	 * Object cache key of the board read model.
	 */
	private const CACHE_KEY = 'board_data';

	/**
	 * Safety TTL in seconds; explicit invalidation on save is the primary path.
	 */
	private const CACHE_TTL = 600;

	/**
	 * Canonical rules for a board that has never stored appearance or motion.
	 *
	 * The admin editor and the front-end board both read this shape, so a legacy
	 * board and a freshly saved board render the same defaults.
	 *
	 * @return array{max_laps:int,appearance:array<string,string>,animation:array{style:string,duration:int}}
	 */
	public static function default_rules(): array {
		return array(
			'max_laps'   => 0,
			'appearance' => array(
				'arrangement' => 'z',
				'theme'       => 'neutral',
				'accent'      => '#c7335b',
				'radius'      => 'medium',
			),
			'animation'  => array(
				'style'    => 'subtle',
				'duration' => 300,
			),
		);
	}

	/**
	 * Dependencies.
	 *
	 * @var array<string,object>
	 */
	private array $deps;

	/**
	 * Store dependencies.
	 *
	 * @param Db             $db       Database contract.
	 * @param Schema         $schema   Table gateway.
	 * @param Clock          $clock    Clock.
	 * @param Transaction    $tx       Transactions.
	 * @param Pools          $pools    Campaign lookup.
	 * @param Board          $board    Board repository.
	 * @param Board_Simulator $sim     Simulator.
	 * @param Settings       $settings Settings.
	 * @param Audit_Service  $audit    Audit.
	 */
	public function __construct(
		Db $db,
		Schema $schema,
		Clock $clock,
		Transaction $tx,
		Pools $pools,
		Board $board,
		Board_Simulator $sim,
		Settings $settings,
		Audit_Service $audit
	) {
		$this->deps = array(
			'db'       => $db,
			'schema'   => $schema,
			'clock'    => $clock,
			'tx'       => $tx,
			'pools'    => $pools,
			'board'    => $board,
			'sim'      => $sim,
			'settings' => $settings,
			'audit'    => $audit,
		);
	}

	/**
	 * Effects metadata for the editor.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function effects(): array {
		return array(
			array(
				'type'    => 'start',
				'label'   => __( '起点', 'sakura-imgopt' ),
				'badge'   => __( '始', 'sakura-imgopt' ),
				'tone'    => 'start',
				'params'  => array(),
				'param'   => null,
				'preview' => array(
					'kind' => 'text',
					'text' => __( '开始旅程', 'sakura-imgopt' ),
				),
			),
			array(
				'type'    => 'empty',
				'label'   => __( '空格', 'sakura-imgopt' ),
				'badge'   => __( '空', 'sakura-imgopt' ),
				'tone'    => 'empty',
				'params'  => array(),
				'param'   => null,
				'preview' => array(
					'kind' => 'text',
					'text' => __( '无事件', 'sakura-imgopt' ),
				),
			),
			array(
				'type'    => 'reward_points',
				'label'   => __( '奖励积分', 'sakura-imgopt' ),
				'badge'   => __( '分', 'sakura-imgopt' ),
				'tone'    => 'reward',
				'params'  => array( 'value' ),
				'param'   => array(
					'key'     => 'value',
					'kind'    => 'number',
					'control' => 'number',
					'label'   => __( '奖励积分', 'sakura-imgopt' ),
					'hint'    => __( '整数，范围 1–100,000,000。', 'sakura-imgopt' ),
					'min'     => 1,
					'max'     => 100000000,
					'step'    => 1,
					'default' => 10,
				),
				'preview' => array(
					'kind'     => 'template',
					'param'    => 'value',
					/* translators: %s: reward points. */
					'template' => __( '+%s 积分', 'sakura-imgopt' ),
				),
			),
			array(
				'type'    => 'reward_balance',
				'label'   => __( '奖励余额', 'sakura-imgopt' ),
				'badge'   => __( '额', 'sakura-imgopt' ),
				'tone'    => 'reward',
				'params'  => array( 'value' ),
				'param'   => array(
					'key'     => 'value',
					'kind'    => 'number',
					'control' => 'number',
					'label'   => __( '奖励余额', 'sakura-imgopt' ),
					'hint'    => __( '大于 0，最多两位小数；单位元。', 'sakura-imgopt' ),
					'min'     => 0.01,
					'max'     => 100000000,
					'step'    => 0.01,
					'default' => 0.1,
				),
				'preview' => array(
					'kind'     => 'template',
					'param'    => 'value',
					'decimals' => 2,
					/* translators: %s: reward amount in yuan. */
					'template' => __( '+%s 元', 'sakura-imgopt' ),
				),
			),
			array(
				'type'    => 'move',
				'label'   => __( '前进 / 后退', 'sakura-imgopt' ),
				'badge'   => __( '移', 'sakura-imgopt' ),
				'tone'    => 'action',
				'params'  => array( 'delta' ),
				'param'   => array(
					'key'     => 'delta',
					'kind'    => 'number',
					'control' => 'number',
					'label'   => __( '移动步数', 'sakura-imgopt' ),
					'hint'    => __( '正数前进，负数后退；不能为 0。', 'sakura-imgopt' ),
					'min'     => -48,
					'max'     => 48,
					'step'    => 1,
					'default' => 1,
				),
				'preview' => array(
					'kind'     => 'signed',
					'param'    => 'delta',
					/* translators: %d: steps forward. */
					'positive' => __( '前进 %d 格', 'sakura-imgopt' ),
					/* translators: %d: steps back. */
					'negative' => __( '后退 %d 格', 'sakura-imgopt' ),
				),
			),
			array(
				'type'    => 'teleport',
				'label'   => __( '传送', 'sakura-imgopt' ),
				'badge'   => __( '传', 'sakura-imgopt' ),
				'tone'    => 'action',
				'params'  => array( 'target' ),
				'param'   => array(
					'key'     => 'target',
					'kind'    => 'number',
					'control' => 'tile',
					'label'   => __( '目标格', 'sakura-imgopt' ),
					'hint'    => __( '目标必须是棋盘内的格子。', 'sakura-imgopt' ),
					'min'     => 0,
					'max'     => 47,
					'step'    => 1,
					'default' => 0,
				),
				'preview' => array(
					'kind'     => 'template',
					'param'    => 'target',
					/* translators: %d: target tile index. */
					'template' => __( '至 %d 格', 'sakura-imgopt' ),
				),
			),
		);
	}

	/**
	 * Read model.
	 *
	 * @return array<string,mixed>
	 */
	public function data() {
		$cached = $this->cached();
		if ( null !== $cached ) {
			return $cached;
		}

		$campaign = $this->deps['pools']->campaign();
		if ( ! $campaign ) {
			return array(
				'campaign' => 0,
				'board'    => null,
				'tiles'    => array(),
				'effects'  => self::effects(),
				'defaults' => self::default_rules(),
			);
		}

		$board = $this->deps['board']->current( (int) $campaign->id, self::BOARD_KEY );
		$tiles = $board ? $this->deps['board']->tiles( (int) $board->id ) : array();
		$rules = $board ? json_decode( (string) ( $board->rules_json ?? '{}' ), true ) : array();
		$rules = $this->normalize_rules( is_array( $rules ) ? $rules : array() );

		$data = array(
			'campaign' => (int) $campaign->id,
			'board'    => $board ? array(
				'id'            => (int) $board->id,
				'tile_count'    => (int) $board->tile_count,
				'snapshot_hash' => (string) $board->snapshot_hash,
				'rules'         => $rules,
			) : null,
			'tiles'    => array_map(
				static function ( $tile ): array {
					return array(
						'index'         => (int) $tile->tile_index,
						'name'          => (string) $tile->name,
						'effect_type'   => (string) $tile->effect_type,
						'effect_params' => json_decode( (string) ( $tile->effect_params ?? '{}' ), true ) ?: array(),
					);
				},
				$tiles
			),
			'effects'  => self::effects(),
			'defaults' => self::default_rules(),
		);

		$this->remember( $data );

		return $data;
	}

	/**
	 * Cached board read model.
	 *
	 * The board is admin-authored configuration that only changes through save(),
	 * so the front page can read it from the object cache instead of three joins
	 * on every request.
	 *
	 * @return array<string,mixed>|null
	 */
	private function cached(): ?array {
		if ( ! function_exists( 'wp_cache_get' ) ) {
			return null;
		}

		$found = false;
		$value = wp_cache_get( self::CACHE_KEY, self::CACHE_GROUP, false, $found );

		return $found && is_array( $value ) ? $value : null;
	}

	/**
	 * Store the board read model.
	 *
	 * @param array<string,mixed> $data Read model.
	 * @return void
	 */
	private function remember( array $data ): void {
		if ( ! function_exists( 'wp_cache_set' ) ) {
			return;
		}

		wp_cache_set( self::CACHE_KEY, $data, self::CACHE_GROUP, self::CACHE_TTL );
	}

	/**
	 * Drop the cached board read model after a write.
	 *
	 * @return void
	 */
	public function flush(): void {
		self::flush_cached();
	}

	/**
	 * Drop the cached board read model from install/uninstall paths.
	 *
	 * @return void
	 */
	public static function flush_cached(): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP );
		}
	}

	/**
	 * Save the board in one transaction.
	 *
	 * @param array $input   Raw input.
	 * @param int   $user_id User ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function save( array $input, int $user_id ) {
		$normalized = $this->normalize( $input );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		$campaign = $this->deps['pools']->campaign();
		if ( ! $campaign ) {
			return new WP_Error( 'board_campaign_missing', __( '尚未创建抽奖活动，请先完成安装。', 'sakura-imgopt' ), array( 'status' => 409 ) );
		}

		$tx = $this->deps['tx'];
		if ( ! $tx->begin() ) {
			return new WP_Error( 'board_save_failed', __( '无法启动棋盘保存事务。', 'sakura-imgopt' ), array( 'status' => 500 ) );
		}

		try {
			if ( ! $this->deps['pools']->campaign_for_update( (int) $campaign->id ) ) {
				throw new RuntimeException( __( '无法锁定抽奖活动。', 'sakura-imgopt' ) );
			}

			$now   = $this->deps['clock']->now();
			$board = $this->deps['board']->current( (int) $campaign->id, self::BOARD_KEY );
			$rules_json = (string) wp_json_encode( $normalized['rules'] );
			$baseline   = (string) ( $input['baseline'] ?? '' );

			if ( '' !== $baseline && $board && ! hash_equals( (string) ( $board->snapshot_hash ?? '' ), $baseline ) ) {
				$tx->rollback();

				return new WP_Error( 'board_baseline_conflict', __( '棋盘已被他人修改，请刷新页面后再保存。', 'sakura-imgopt' ), array( 'status' => 409 ) );
			}

			if ( $board ) {
				$board_id = (int) $board->id;
				$updated  = $this->deps['db']->update(
					$this->deps['schema']->table( 'boards' ),
					array(
						'tile_count'    => $normalized['tile_count'],
						'rules_json'    => $rules_json,
						'snapshot_hash' => $normalized['hash'],
						'updated_at'    => $now,
					),
					array( 'id' => $board_id ),
					array( '%d', '%s', '%s', '%s' ),
					array( '%d' )
				);
				if ( false === $updated ) {
					throw new RuntimeException( __( '无法更新棋盘。', 'sakura-imgopt' ) );
				}
			} else {
				$board_id = (int) $this->deps['db']->insert(
					$this->deps['schema']->table( 'boards' ),
					array(
						'campaign_id'   => (int) $campaign->id,
						'board_key'     => self::BOARD_KEY,
						'name'          => __( '骰子棋盘', 'sakura-imgopt' ),
						'tile_count'    => $normalized['tile_count'],
						'rules_json'    => $rules_json,
						'snapshot_hash' => $normalized['hash'],
						'created_at'    => $now,
						'updated_at'    => $now,
					)
				);
				if ( ! $board_id ) {
					throw new RuntimeException( __( '无法创建棋盘。', 'sakura-imgopt' ) );
				}
			}

			$deleted = $this->deps['db']->query( $this->deps['db']->prepare( 'DELETE FROM ' . $this->deps['schema']->table( 'board_tiles' ) . ' WHERE board_id=%d', $board_id ) );
			if ( false === $deleted ) {
				throw new RuntimeException( __( '无法清理旧棋盘格子。', 'sakura-imgopt' ) );
			}
			foreach ( $normalized['tiles'] as $tile ) {
				$ok = $this->deps['db']->insert(
					$this->deps['schema']->table( 'board_tiles' ),
					array(
						'board_id'      => $board_id,
						'tile_index'    => $tile['index'],
						'name'          => $tile['name'],
						'effect_type'   => $tile['effect_type'],
						'effect_params' => (string) wp_json_encode( $tile['effect_params'] ),
						'status'        => 1,
					)
				);
				if ( false === $ok ) {
					throw new RuntimeException( __( '无法写入棋盘格子。', 'sakura-imgopt' ) );
				}
			}

			if ( ! $tx->commit() ) {
				throw new RuntimeException( __( '无法提交棋盘保存事务。', 'sakura-imgopt' ) );
			}
		} catch ( Throwable $exception ) {
			$tx->rollback();
			$this->deps['audit']->record( 'board', 'failed', $exception->getMessage(), array(), '', $user_id );

			return new WP_Error( 'board_save_failed', $exception->getMessage(), array( 'status' => 500 ) );
		}

		$this->flush();

		$this->deps['audit']->record( 'board', 'success', __( '棋盘已保存', 'sakura-imgopt' ), array( 'tile_count' => $normalized['tile_count'], 'hash' => $normalized['hash'] ), '', $user_id );

		return $this->data();
	}

	/**
	 * Replay the board; never writes.
	 *
	 * @param array|null $tiles Optional tile set.
	 * @param int        $rolls Rolls.
	 * @return array<string,mixed>|WP_Error
	 */
	public function simulate( ?array $tiles, int $rolls = 200000 ) {
		if ( null !== $tiles ) {
			$normalized = $this->normalize( array( 'tiles' => $tiles ) );
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}
			$keyed = array();
			foreach ( $normalized['tiles'] as $tile ) {
				$keyed[ $tile['index'] ] = $tile;
			}
		} else {
			$data = $this->data();
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$keyed = array();
			foreach ( $data['tiles'] as $tile ) {
				$keyed[ $tile['index'] ] = $tile;
			}
		}

		if ( count( $keyed ) < 2 ) {
			return new WP_Error( 'board_simulate_empty', __( '请先保存至少两格的棋盘。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		$rolls = max( 1, min( 1000000, $rolls ) );
		try {
			$sim = $this->deps['sim']->simulate( $keyed, $rolls );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'board_simulate_failed', $exception->getMessage(), array( 'status' => 400 ) );
		}

		$cost  = max( 0.0, (float) $this->deps['settings']->float( 'lottery_dice_cost' ) );
		$points = (float) $sim['points'];
		$balance = (float) $sim['balance'];
		$value = ( $points * 0.01 ) + $balance;
		$distribution = array();
		foreach ( $sim['tiles'] as $index => $hits ) {
			$distribution[] = array( 'index' => (int) $index, 'hits' => (int) $hits, 'rate' => $hits / $rolls );
		}

		return array(
			'rolls'                => $rolls,
			'distribution'         => $distribution,
			'points'               => $points,
			'balance'              => $balance,
			'expected_value'       => $value,
			'return_rate'          => $cost > 0 ? $value / $cost : 0.0,
			'circulable_expected'  => $value,
			'cost'                 => $cost,
		);
	}

	/**
	 * Validate and normalize input tiles/rules.
	 *
	 * @param array $input Raw input.
	 * @return array{tiles:array<int,array<string,mixed>>,tile_count:int,rules:array<string,mixed>,hash:string}|WP_Error
	 */
	private function normalize( array $input ) {
		$raw = $input['tiles'] ?? array();
		if ( ! is_array( $raw ) ) {
			return new WP_Error( 'board_tiles_invalid', __( '棋盘格子格式无效。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}

		$tiles = array();
		foreach ( array_values( $raw ) as $index => $tile ) {
			if ( ! is_array( $tile ) ) {
				return new WP_Error( 'board_tiles_invalid', __( '棋盘格子格式无效。', 'sakura-imgopt' ), array( 'status' => 400 ) );
			}
			$params = isset( $tile['effect_params'] ) && is_array( $tile['effect_params'] ) ? $tile['effect_params'] : array();
			$tiles[] = array(
				'index'         => $index,
				'name'          => mb_substr( trim( wp_strip_all_tags( (string) ( $tile['name'] ?? '' ) ) ), 0, 190 ),
				'effect_type'   => strtolower( trim( (string) ( $tile['effect_type'] ?? 'empty' ) ) ),
				'effect_params' => $params,
			);
		}

		$keyed = array();
		foreach ( $tiles as $tile ) {
			$keyed[ $tile['index'] ] = $tile;
		}
		$valid = $this->deps['sim']->validate( $keyed );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$rules = $this->normalize_rules(
			array(
				'max_laps'   => $input['max_laps'] ?? 0,
				'appearance' => isset( $input['appearance'] ) && is_array( $input['appearance'] ) ? $input['appearance'] : array(),
				'animation'  => isset( $input['animation'] ) && is_array( $input['animation'] ) ? $input['animation'] : array(),
			)
		);

		return array(
			'tiles'      => $tiles,
			'tile_count' => count( $tiles ),
			'rules'      => $rules,
			'hash'       => $this->deps['sim']->snapshot_hash( $keyed, $rules ),
		);
	}

	/**
	 * Whitelist appearance settings.
	 *
	 * @param array $raw Raw.
	 * @return array<string,string>
	 */
	private function appearance( array $raw ): array {
		$defaults    = self::default_rules()['appearance'];
		$arrangement = in_array( ( $raw['arrangement'] ?? '' ), array( 'z', 's', 'spiral' ), true ) ? (string) $raw['arrangement'] : $defaults['arrangement'];
		$theme       = in_array( ( $raw['theme'] ?? '' ), array( 'neutral', 'warm', 'ink' ), true ) ? (string) $raw['theme'] : $defaults['theme'];
		$accent      = preg_match( '/^#[0-9a-fA-F]{6}$/', (string) ( $raw['accent'] ?? '' ) ) ? (string) $raw['accent'] : $defaults['accent'];
		$radius      = in_array( ( $raw['radius'] ?? '' ), array( 'square', 'medium', 'round' ), true ) ? (string) $raw['radius'] : $defaults['radius'];

		return array( 'arrangement' => $arrangement, 'theme' => $theme, 'accent' => $accent, 'radius' => $radius );
	}

	/**
	 * Whitelist animation settings.
	 *
	 * @param array $raw Raw.
	 * @return array<string,mixed>
	 */
	private function animation( array $raw ): array {
		$defaults = self::default_rules()['animation'];
		$style    = in_array( ( $raw['style'] ?? '' ), array( 'none', 'subtle', 'playful' ), true ) ? (string) $raw['style'] : $defaults['style'];
		$duration = max( 100, min( 1200, (int) ( $raw['duration'] ?? $defaults['duration'] ) ) );

		return array( 'style' => $style, 'duration' => $duration );
	}

	/**
	 * Merge stored rules with the canonical defaults.
	 *
	 * Appearance and motion are presentation-only, but they live inside the
	 * rules object so one save end-point carries the whole board. Reading them
	 * through the same normaliser keeps a legacy board and a new board equal.
	 *
	 * @param array<string,mixed> $raw Stored or submitted rules.
	 * @return array{max_laps:int,appearance:array<string,string>,animation:array{style:string,duration:int}}
	 */
	private function normalize_rules( array $raw ): array {
		$appearance = isset( $raw['appearance'] ) && is_array( $raw['appearance'] ) ? $raw['appearance'] : array();
		$animation  = isset( $raw['animation'] ) && is_array( $raw['animation'] ) ? $raw['animation'] : array();

		return array(
			'max_laps'   => max( 0, min( 100000, (int) ( $raw['max_laps'] ?? 0 ) ) ),
			'appearance' => $this->appearance( $appearance ),
			'animation'  => $this->animation( $animation ),
		);
	}
}
