<?php
/**
 * Physical prize claim submission with AES-256-GCM at rest.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use Sakura\ImageOptimizer\Zibll\Lottery\Support\User_Exception;
use Throwable;
use WP_Error;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Events;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Requests;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Db;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Transaction;

/**
 * Validates, encrypts and stores one physical claim.
 */
final class Claims_Service {

	/**
	 * Allowed award statuses for a claim.
	 *
	 * Physical prizes wait in `pending_claim`, virtual prizes wait in
	 * `manual_pending`; both become `claim_submitted` once the winner answers.
	 */
	public const STATUSES = array( 'pending_claim', 'manual_pending', 'claim_submitted' );

	/**
	 * Dependencies.
	 *
	 * @var array<string,object>
	 */
	private array $deps;

	/**
	 * Store dependencies.
	 *
	 * @param Db           $db       Database contract.
	 * @param Schema       $schema   Table gateway.
	 * @param Clock        $clock    Clock.
	 * @param Transaction  $tx       Transactions.
	 * @param Requests     $requests Requests repository.
	 * @param Events       $events   Events repository.
	 * @param Audit_Service $audit   Audit.
	 */
	public function __construct( Db $db, Schema $schema, Clock $clock, Transaction $tx, Requests $requests, Events $events, Audit_Service $audit ) {
		$this->deps = array( 'db' => $db, 'schema' => $schema, 'clock' => $clock, 'tx' => $tx, 'requests' => $requests, 'events' => $events, 'audit' => $audit );
	}

	/**
	 * Submit or update one claim.
	 *
	 * Physical prizes collect a delivery address; virtual prizes (memberships,
	 * accounts and the like) collect the receiving account instead. Both end in
	 * the same `claim_submitted` state so the fulfillment queue reads one status.
	 *
	 * @param int                 $user_id    User ID.
	 * @param int                 $request_id Request ID.
	 * @param array<string,mixed> $fields     physical: name/phone/address; virtual: account/note.
	 * @return array{message:string,claim_status:string}|WP_Error
	 */
	public function submit( int $user_id, int $request_id, array $fields ) {
		$name    = trim( wp_strip_all_tags( (string) ( $fields['name'] ?? '' ) ) );
		$phone   = preg_replace( '/[\s-]+/', '', (string) ( $fields['phone'] ?? '' ) ) ?? '';
		$address = trim( wp_strip_all_tags( (string) ( $fields['address'] ?? '' ) ) );
		$account = trim( wp_strip_all_tags( (string) ( $fields['account'] ?? '' ) ) );
		$note    = trim( wp_strip_all_tags( (string) ( $fields['note'] ?? '' ) ) );

		$tx = $this->deps['tx'];
		if ( ! $tx->begin() ) {
			return new WP_Error( 'claim_failed', __( '无法启动领取事务。', 'sakura-imgopt' ), array( 'status' => 500 ) );
		}

		try {
			$request = $this->deps['requests']->find_by_id_for_update( $request_id );
			if ( ! $request || (int) $request->user_id !== $user_id ) {
				throw new User_Exception( __( '中奖记录不存在或不属于当前用户。', 'sakura-imgopt' ) );
			}

			$type   = sanitize_key( (string) ( $request->prize_type ?? '' ) );
			$status = (string) ( $request->award_status ?? '' );

			if ( ! in_array( $type, array( 'physical', 'virtual' ), true ) ) {
				throw new User_Exception( __( '该奖品无需填写领取信息。', 'sakura-imgopt' ) );
			}
			if ( ! in_array( $status, self::STATUSES, true ) ) {
				throw new User_Exception( __( '该奖品当前状态不可领取。', 'sakura-imgopt' ) );
			}

			$payload = array(
				'version'      => 2,
				'user_id'      => $user_id,
				'request_id'   => $request_id,
				'kind'         => $type,
				'submitted_at' => '',
			);

			if ( 'physical' === $type ) {
				if ( '' === $name || mb_strlen( $name ) > 50 ) {
					throw new User_Exception( __( '请填写收件人姓名（50 字以内）。', 'sakura-imgopt' ) );
				}
				if ( ! preg_match( '/^(?:\+?86)?1[3-9]\d{9}$/', $phone ) ) {
					throw new User_Exception( __( '请填写有效的手机号。', 'sakura-imgopt' ) );
				}
				if ( mb_strlen( $address ) < 5 || mb_strlen( $address ) > 255 ) {
					throw new User_Exception( __( '请填写详细收货地址（5-255 字）。', 'sakura-imgopt' ) );
				}
				if ( 'pending_claim' !== $status && 'claim_submitted' !== $status ) {
					throw new User_Exception( __( '该奖品当前状态不可领取。', 'sakura-imgopt' ) );
				}

				$payload['name']    = $name;
				$payload['phone']   = $phone;
				$payload['address'] = $address;
			} else {
				if ( mb_strlen( $account ) < 2 || mb_strlen( $account ) > 80 ) {
					throw new User_Exception( __( '请填写接收账号（2-80 字，如 QQ / 邮箱 / 平台账号）。', 'sakura-imgopt' ) );
				}
				if ( mb_strlen( $note ) > 200 ) {
					throw new User_Exception( __( '补充说明请控制在 200 字以内。', 'sakura-imgopt' ) );
				}

				$payload['account'] = $account;
				$payload['note']    = $note;
			}

			$now                    = $this->deps['clock']->now();
			$payload['submitted_at'] = $now;
			$data                   = $this->encrypt( $payload );
			$table                  = $this->deps['schema']->table( 'claims' );
			$ok                     = $this->deps['db']->query(
				$this->deps['db']->prepare(
					"INSERT INTO {$table} (request_id,user_id,claim_data,claim_status,tracking_data,submitted_at,updated_at) VALUES (%d,%d,%s,'submitted','',%s,%s) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),claim_data=VALUES(claim_data),claim_status='submitted',updated_at=VALUES(updated_at)",
					$request_id,
					$user_id,
					$data,
					$now,
					$now
				)
			);
			if ( false === $ok ) {
				throw new User_Exception( __( '无法保存领取信息。', 'sakura-imgopt' ) );
			}

			if ( ! $this->deps['requests']->update(
				$request_id,
				array( 'award_status' => 'claim_submitted', 'fulfillment_status' => 'pending', 'updated_at' => $now )
			) ) {
				throw new User_Exception( __( '无法更新中奖状态。', 'sakura-imgopt' ) );
			}

			$this->deps['events']->add( $request_id, 'claim_submitted', 'success', array( 'channel' => 'rest', 'kind' => $type ) );
			if ( ! $tx->commit() ) {
				throw new User_Exception( __( '无法提交领取事务。', 'sakura-imgopt' ) );
			}
		} catch ( Throwable $exception ) {
			$tx->rollback();
			$this->deps['audit']->record( 'claim', 'failed', $exception->getMessage(), array( 'request_id' => $request_id ), '', $user_id );

			$safe = $exception instanceof User_Exception ? $exception->getMessage() : __( '领取失败，请稍后再试。', 'sakura-imgopt' );

			return new WP_Error( 'claim_failed', $safe, array( 'status' => 400 ) );
		}

		$this->deps['audit']->record( 'claim', 'success', __( '已提交领取信息', 'sakura-imgopt' ), array( 'request_id' => $request_id ), '', $user_id );

		return array( 'message' => __( '领取信息已提交。', 'sakura-imgopt' ), 'claim_status' => 'submitted' );
	}

	/**
	 * Shipping records for a page of requests, keyed by request ID.
	 *
	 * One query per page: the user-center list asks for its whole page at once so
	 * a physical row never costs its own statement.
	 *
	 * @param array<int,int> $request_ids Request IDs.
	 * @return array<int,array<string,string>>
	 */
	public function tracking_map( array $request_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $request_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}

		$table        = $this->deps['schema']->table( 'claims' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $this->deps['db']->get_results(
			$this->deps['db']->prepare( "SELECT request_id,tracking_data FROM {$table} WHERE request_id IN ({$placeholders})", ...$ids )
		);
		$out          = array();

		foreach ( (array) $rows as $row ) {
			$tracking = json_decode( (string) ( $row->tracking_data ?? '' ), true );
			// Physical rows carry a tracking number, virtual rows carry delivery
			// content; either one is worth showing in the user-center list.
			if ( ! is_array( $tracking ) || ( empty( $tracking['number'] ) && empty( $tracking['content'] ) ) ) {
				continue;
			}
			$out[ (int) $row->request_id ] = $tracking;
		}

		return $out;
	}

	/**
	 * Store the shipping record of one request.
	 *
	 * @param int                 $request_id Request ID.
	 * @param array<string,mixed> $tracking   company_code/company_name/number/note/shipped_at.
	 * @param string              $now        Now.
	 * @return bool
	 */
	public function save_tracking( int $request_id, int $user_id, array $tracking, string $now ): bool {
		$data = function_exists( 'wp_json_encode' ) ? wp_json_encode( $tracking ) : json_encode( $tracking ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$json = (string) ( is_string( $data ) ? $data : '{}' );
		$table = $this->deps['schema']->table( 'claims' );

		// A virtual prize may be delivered before the winner ever sends a claim
		// row, so shipping data has to create one. An existing row keeps its
		// encrypted claim payload and only picks up the new tracking blob.
		$ok = $this->deps['db']->query(
			$this->deps['db']->prepare(
				"INSERT INTO {$table} (request_id,user_id,claim_data,claim_status,tracking_data,submitted_at,updated_at) VALUES (%d,%d,'','none',%s,%s,%s) ON DUPLICATE KEY UPDATE tracking_data=VALUES(tracking_data),updated_at=VALUES(updated_at)",
				$request_id,
				$user_id,
				$json,
				$now,
				$now
			)
		);

		return false !== $ok;
	}

	/**
	 * Decrypt a stored claim (admin/CLI use).
	 *
	 * @param string $payload    Stored ciphertext.
	 * @param int    $request_id Request ID for AAD.
	 * @param int    $user_id    User ID for AAD.
	 * @return array<string,mixed>|WP_Error
	 */
	public function decrypt( string $payload, int $request_id = 0, int $user_id = 0 ) {
		// Current format: JSON envelope + auth salt key.
		$pack = json_decode( $payload, true );
		if ( is_array( $pack ) && ! empty( $pack['iv'] ) && ! empty( $pack['tag'] ) && isset( $pack['data'] ) ) {
			$iv   = base64_decode( (string) $pack['iv'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$tag  = base64_decode( (string) $pack['tag'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$data = base64_decode( (string) $pack['data'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false !== $iv && false !== $tag && false !== $data ) {
				$plain = $this->openssl_decrypt( $data, $iv, $tag, $this->key(), $request_id > 0 && $user_id > 0 ? $this->aad( $request_id, $user_id ) : '' );
				if ( false === $plain && $request_id > 0 && $user_id > 0 ) {
					// Rows written before AAD binding was introduced.
					$plain = $this->openssl_decrypt( $data, $iv, $tag, $this->key() );
				}
				if ( false !== $plain ) {
					$decoded = json_decode( $plain, true );

					return is_array( $decoded ) ? $decoded : new WP_Error( 'claim_payload_invalid', __( '领取信息内容无效。', 'sakura-imgopt' ) );
				}
			}
		}

		// Legacy format: raw base64(iv12|tag16|cipher), key derived from secure_auth+nonce.
		$raw = base64_decode( $payload, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false !== $raw && strlen( $raw ) >= 29 ) {
			$plain = $this->openssl_decrypt( substr( $raw, 28 ), substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), $this->legacy_key() );
			if ( false !== $plain ) {
				$decoded = json_decode( $plain, true );
				if ( is_array( $decoded ) ) {
					return $decoded;
				}
			}
		}

		return new WP_Error( 'claim_decrypt_failed', __( '无法解密领取信息。', 'sakura-imgopt' ) );
	}

	/**
	 * Decrypt raw AES-256-GCM bytes with a given key.
	 *
	 * @param string $cipher Ciphertext.
	 * @param string $iv     IV.
	 * @param string $tag    Tag.
	 * @param string $key    Key.
	 * @return string|false
	 */
	private function openssl_decrypt( string $cipher, string $iv, string $tag, string $key, string $aad = '' ) {
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return false;
		}

		return openssl_decrypt( $cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad );
	}

	/**
	 * Additional authenticated data for one claim.
	 *
	 * @param int $request_id Request ID.
	 * @param int $user_id    User ID.
	 * @return string
	 */
	private function aad( int $request_id, int $user_id ): string {
		return 'sakura_lottery_claim|' . $request_id . '|' . $user_id;
	}

	/**
	 * Encrypt a claim payload into one base64 JSON blob.
	 *
	 * @param array<string,mixed> $payload Claim payload.
	 * @return string
	 * @throws User_Exception When OpenSSL fails.
	 */
	private function encrypt( array $payload ): string {
		$iv   = random_bytes( 12 );
		$tag  = '';
		$aad  = $this->aad( (int) ( $payload['request_id'] ?? 0 ), (int) ( $payload['user_id'] ?? 0 ) );
		$data = openssl_encrypt( (string) wp_json_encode( $payload ), 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, $iv, $tag, $aad );
		if ( false === $data ) {
			throw new User_Exception( __( '无法加密领取信息。', 'sakura-imgopt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caller converts it to a WP_Error.
		}

		return (string) wp_json_encode(
			array(
				'v'    => 1,
				'iv'   => base64_encode( $iv ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'tag'  => base64_encode( $tag ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'data' => base64_encode( $data ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			)
		);
	}

	/**
	 * 32-byte key derived from the site salt.
	 *
	 * @return string
	 */
	private function key(): string {
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'sakura-lottery';

		return hash( 'sha256', $salt . '|sakura_lottery_claim', true );
	}

	/**
	 * Legacy 32-byte key (zibll-site-enhance 2.66.1).
	 *
	 * @return string
	 */
	private function legacy_key(): string {
		if ( ! function_exists( 'wp_salt' ) ) {
			return hash( 'sha256', 'sakura-lottery', true );
		}

		return hash( 'sha256', wp_salt( 'secure_auth' ) . wp_salt( 'nonce' ), true );
	}
}
