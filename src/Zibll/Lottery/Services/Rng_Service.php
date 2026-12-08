<?php
/**
 * Committed, publicly verifiable lottery randomness.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use InvalidArgumentException;
use RuntimeException;
use WP_Error;

/**
 * HMAC-SHA256 commitment plus rejection sampling over uint32be.
 *
 * Byte-for-byte compatible with ZSE_Lottery_Engine 2.66.1: the same salt,
 * context and range produce the same seed, commitment and roll.
 */
final class Rng_Service {

	/**
	 * Proof format written with every settlement.
	 */
	public const VERSION = 'hmac_sha256_commit_v1';

	/**
	 * Public algorithm identifier.
	 */
	public const ALGORITHM = 'HMAC-SHA256/rejection-sampling/uint32be';

	/**
	 * Site salt used to derive seeds; injected so tests can pin it.
	 *
	 * @var string
	 */
	private string $salt;

	/**
	 * Store the salt only.
	 *
	 * @param string $salt Usually wp_salt( 'nonce' ).
	 */
	public function __construct( string $salt ) {
		$this->salt = $salt;
	}

	/**
	 * Derive the per-request seed from its public context.
	 *
	 * @param string $context Immutable context string.
	 * @return string 64 lowercase hex characters.
	 */
	public function seed( string $context ): string {
		return hash_hmac( 'sha256', $context, $this->salt );
	}

	/**
	 * Commitment stored before the result is known.
	 *
	 * @param string $seed    Seed hex.
	 * @param string $context Immutable context string.
	 * @return string
	 */
	public function commitment( string $seed, string $context ): string {
		return hash( 'sha256', $seed . '|' . $context );
	}

	/**
	 * Unbiased integer in [min, max] from a committed seed.
	 *
	 * @param string $seed_hex 64 hex characters.
	 * @param string $context  Context used for this draw.
	 * @param int    $min      Inclusive lower bound.
	 * @param int    $max      Inclusive upper bound.
	 * @return int
	 * @throws InvalidArgumentException When inputs are invalid.
	 * @throws RuntimeException When no unbiased value is found.
	 */
	public function roll( string $seed_hex, string $context, int $min, int $max ): int {
		$seed = ctype_xdigit( $seed_hex ) && 64 === strlen( $seed_hex ) ? hex2bin( $seed_hex ) : false;
		$span = $max - $min + 1;
		if ( false === $seed || $span < 1 || $span > 0x100000000 ) {
			throw new InvalidArgumentException( __( '抽奖随机参数无效。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Visitor-facing message; the REST layer escapes it.
		}

		$ceiling = intdiv( 0x100000000, $span ) * $span;
		for ( $counter = 0; $counter < 128; ++$counter ) {
			$bytes = hash_hmac( 'sha256', $context . '|' . $counter, $seed, true );
			$value = unpack( 'Nvalue', substr( $bytes, 0, 4 ) )['value'];
			if ( $value < $ceiling ) {
				return $min + ( $value % $span );
			}
		}

		throw new RuntimeException( __( '无法生成无偏随机数。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Visitor-facing message; the REST layer escapes it.
	}

	/**
	 * Build the public proof for one draw.
	 *
	 * @param string $context Immutable context string.
	 * @param int    $min     Inclusive lower bound.
	 * @param int    $max     Inclusive upper bound.
	 * @param string $purpose "pool" or "dice".
	 * @return array<string,mixed>
	 */
	public function proof( string $context, int $min, int $max, string $purpose = 'pool' ): array {
		$seed       = $this->seed( $context );
		$commitment = $this->commitment( $seed, $context );

		return array(
			'version'       => self::VERSION,
			'commitment'    => $commitment,
			'seed'          => $seed,
			'context'       => $context,
			'purpose'       => $purpose,
			'random_method' => self::ALGORITHM,
			'min'           => $min,
			'max'           => $max,
			'roll'          => $this->roll( $seed, $context . '|' . $purpose, $min, $max ),
		);
	}

	/**
	 * Independently replay one public proof without database access.
	 *
	 * @param array<string,mixed> $proof Public proof.
	 * @return true|WP_Error
	 */
	public function verify( array $proof ) {
		foreach ( array( 'version', 'commitment', 'seed', 'context', 'purpose', 'random_method', 'min', 'max', 'roll' ) as $key ) {
			if ( ! array_key_exists( $key, $proof ) ) {
				return new WP_Error( 'rng_proof_incomplete', __( '随机证明字段不完整。', 'sakura-imgopt' ) );
			}
		}

		$seed       = strtolower( (string) $proof['seed'] );
		$context    = (string) $proof['context'];
		$commitment = strtolower( (string) $proof['commitment'] );
		$purpose    = strtolower( trim( (string) $proof['purpose'] ) );
		$min        = (int) $proof['min'];
		$max        = (int) $proof['max'];
		$roll       = (int) $proof['roll'];

		if ( self::VERSION !== (string) $proof['version'] || self::ALGORITHM !== (string) $proof['random_method'] ) {
			return new WP_Error( 'rng_proof_version_invalid', __( '随机证明版本或算法不受支持。', 'sakura-imgopt' ) );
		}
		if ( 64 !== strlen( $seed ) || ! ctype_xdigit( $seed ) || 64 !== strlen( $commitment ) || ! ctype_xdigit( $commitment ) ) {
			return new WP_Error( 'rng_proof_encoding_invalid', __( '随机证明编码无效。', 'sakura-imgopt' ) );
		}
		if ( ! hash_equals( $commitment, $this->commitment( $seed, $context ) ) ) {
			return new WP_Error( 'rng_commitment_mismatch', __( '随机种子与预先承诺不匹配。', 'sakura-imgopt' ) );
		}
		if ( ! in_array( $purpose, array( 'pool', 'dice' ), true ) || 1 !== $min || $max < $min || $max > 0x100000000 ) {
			return new WP_Error( 'rng_proof_range_invalid', __( '随机证明范围无效。', 'sakura-imgopt' ) );
		}

		try {
			$expected = $this->roll( $seed, $context . '|' . $purpose, $min, $max );
		} catch ( \Throwable $exception ) {
			return new WP_Error( 'rng_proof_replay_failed', __( '无法复算随机证明。', 'sakura-imgopt' ) );
		}

		if ( $roll !== $expected ) {
			return new WP_Error( 'rng_roll_mismatch', __( '随机点数复算不一致。', 'sakura-imgopt' ) );
		}
		if ( 'pool' === $purpose && ! empty( $proof['eligible_items'] ) ) {
			$eligible = is_array( $proof['eligible_items'] ) ? $proof['eligible_items'] : array();
			$canonical = array();
			$estimate  = 0;
			$selected  = null;
			foreach ( $eligible as $item ) {
				if ( ! is_array( $item ) || 2 !== count( $item ) || (int) ( $item[0] ?? 0 ) < 1 || (int) ( $item[1] ?? 0 ) < 1 ) {
					return new WP_Error( 'rng_pool_evidence_invalid', __( '奖池候选权重证据无效。', 'sakura-imgopt' ) );
				}
				$canonical[] = array( (int) $item[0], (int) $item[1] );
				$start = $estimate + 1;
				$estimate += (int) $item[1];
				if ( null === $selected && $roll >= $start && $roll <= $estimate ) {
					$selected = array( (int) $item[0], $start, $estimate );
				}
			}
			$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $canonical ) : json_encode( $canonical );
			if ( $estimate !== $max || ! hash_equals( hash( 'sha256', (string) $json ), strtolower( (string) $proof['eligible_hash'] ) ) ) {
				return new WP_Error( 'rng_pool_total_mismatch', __( '奖池候选总权重或摘要不一致。', 'sakura-imgopt' ) );
			}
			if ( null === $selected || (int) $proof['selected_pool_item_id'] !== $selected[0] || (int) $proof['selected_range_start'] !== $selected[1] || (int) $proof['selected_range_end'] !== $selected[2] ) {
				return new WP_Error( 'rng_pool_selection_mismatch', __( '随机点数与命中奖项区间不一致。', 'sakura-imgopt' ) );
			}
		}

		if ( 'dice' === $purpose && 6 !== $max ) {
			return new WP_Error( 'rng_dice_range_invalid', __( '骰子随机范围不是 1 至 6。', 'sakura-imgopt' ) );
		}

		return true;
	}
}
