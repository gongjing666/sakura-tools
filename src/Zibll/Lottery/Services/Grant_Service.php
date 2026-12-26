<?php
/**
 * Builds idempotent grants for physical and virtual prizes.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Grants;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Events;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Requests;
use Sakura\ImageOptimizer\Support\Boundary;
use RuntimeException;
use Throwable;
use WP_Error;

/**
 * Grant enqueue semantics ported from Engine::enqueue_grant.
 */
final class Grant_Service {

	/**
	 * Grant repository.
	 *
	 * @var Grants
	 */
	private Grants $grants;

	/**
	 * Requests repository (optional).
	 *
	 * @var Requests|null
	 */
	private ?Requests $requests;

	/**
	 * Events repository (optional).
	 *
	 * @var Events|null
	 */
	private ?Events $events;

	/**
	 * Store dependencies.
	 *
	 * @param Grants        $grants   Grant repository.
	 * @param Requests|null $requests Requests repository.
	 * @param Events|null   $events   Events repository.
	 */
	public function __construct( Grants $grants, ?Requests $requests = null, ?Events $events = null ) {
		$this->grants   = $grants;
		$this->requests = $requests;
		$this->events   = $events;
	}

	/**
	 * Enqueue a grant for a physical or virtual prize.
	 *
	 * @param int    $request_id Request ID.
	 * @param int    $user_id    User ID.
	 * @param object $prize      Prize row with prize_type, prize_catalog_id, name, prize_value, payload.
	 * @param string $uuid       Request UUID.
	 * @return array{status:string,payload:array<string,mixed>}|WP_Error
	 */
	public function enqueue( int $request_id, int $user_id, object $prize, string $uuid ) {
		$type = strtolower( trim( (string) ( $prize->prize_type ?? '' ) ) );
		if ( ! in_array( $type, array( 'physical', 'virtual' ), true ) ) {
			return new WP_Error( 'invalid_grant_type', __( '奖品发放类型无效。', 'sakura-imgopt' ) );
		}

		$catalog_id = (int) ( $prize->prize_catalog_id ?? 0 );
		if ( $catalog_id < 1 ) {
			return new WP_Error( 'grant_catalog_missing', __( '奖品目录映射无效。', 'sakura-imgopt' ) );
		}

		$key        = hash( 'sha256', $uuid . '|award|' . $catalog_id );
		$raw_config = $prize->payload ?? array();
		$config     = is_array( $raw_config ) ? $raw_config : json_decode( (string) $raw_config, true );
		$payload    = array(
			'prize_name'  => (string) ( $prize->name ?? '' ),
			'prize_value' => (float) ( $prize->prize_value ?? 0 ),
			'config'      => is_array( $config ) ? $config : array(),
		);

		$ok = $this->grants->enqueue( $key, $request_id, $user_id, $catalog_id, 'award_' . $type, $payload );
		if ( ! $ok ) {
			return new WP_Error( 'grant_enqueue_failed', __( '无法创建发奖凭证。', 'sakura-imgopt' ) );
		}

		return array(
			'status'  => 'physical' === $type ? 'pending_claim' : 'manual_pending',
			'payload' => array(),
		);
	}

	/**
	 * Process due grants once. Virtual prizes are delivered in place; physical
	 * prizes wait for the user's claim.
	 *
	 * @param int $limit Batch size.
	 * @return array{processed:int,fulfilled:int,awaiting_claim:int,failed:int,recovered:int,counts:array<string,int>}
	 */
	public function process( int $limit = 20 ): array {
		return (array) Boundary::worker(
			'lottery/worker/grants',
			fn() => $this->process_worker( $limit ),
			array()
		);
	}

	/**
	 * Process body; failures escape to process().
	 *
	 * @param int $limit Batch size.
	 * @return array{processed:int,fulfilled:int,awaiting_claim:int,failed:int,recovered:int,counts:array<string,int>}
	 */
	private function process_worker( int $limit = 20 ): array {
		$recovered = $this->grants->recover_expired_leases();
		$due       = $this->grants->due( max( 1, $limit ) );
		$out       = array( 'processed' => 0, 'fulfilled' => 0, 'awaiting_claim' => 0, 'failed' => 0, 'recovered' => $recovered );

		foreach ( $due as $grant ) {
			$id = (int) ( $grant->id ?? 0 );
			if ( $id < 1 || ! $this->grants->claim( $id ) ) {
				continue;
			}
			++$out['processed'];
			$operation  = (string) ( $grant->operation ?? '' );
			$request_id = (int) ( $grant->request_id ?? 0 );
			$attempt    = (int) ( $grant->attempt_count ?? 0 ) + 1;

			try {
				if ( 'award_physical' === $operation ) {
					if ( ! $this->grants->mark( $id, 'delivered', '', null ) ) {
						throw new RuntimeException( __( '无法标记实物发奖凭证。', 'sakura-imgopt' ) );
					}
					if ( $this->requests && $request_id > 0 ) {
						// The winner may have submitted a claim, or an admin may
						// have shipped the parcel, before this hourly worker ran.
						// Only the still-waiting row may be touched.
						$this->requests->advance_from_grant(
							$request_id,
							'pending_claim',
							'pending_claim',
							'claim_pending',
							(string) current_time( 'mysql' )
						);
					}
					if ( $this->events && $request_id > 0 ) {
						$this->events->add( $request_id, 'grant_done', 'success', array( 'grant_id' => $id, 'operation' => $operation ) );
					}
					++$out['awaiting_claim'];
					continue;
				}

				if ( 'award_virtual' === $operation ) {
					if ( ! $this->grants->mark( $id, 'delivered', '', null ) ) {
						throw new RuntimeException( __( '无法标记虚拟发奖凭证。', 'sakura-imgopt' ) );
					}
					if ( $this->requests && $request_id > 0 ) {
						$this->requests->advance_from_grant(
							$request_id,
							'manual_pending',
							'manual_pending',
							'manual_pending',
							(string) current_time( 'mysql' )
						);
					}
					if ( $this->events && $request_id > 0 ) {
						$this->events->add( $request_id, 'grant_done', 'success', array( 'grant_id' => $id, 'operation' => $operation, 'manual' => true ) );
					}
					++$out['fulfilled'];
					continue;
				}

				throw new RuntimeException( __( '未知发奖操作。', 'sakura-imgopt' ) );
			} catch ( Throwable $exception ) {
				$status = $attempt >= 5 ? 'failed_terminal' : 'retry_wait';
				$delay  = min( 3600, 30 * ( 2 ** min( 6, $attempt ) ) );
				$next   = wp_date( 'Y-m-d H:i:s', time() + $delay, wp_timezone() );
				$this->grants->mark( $id, $status, mb_substr( $exception->getMessage(), 0, 255 ), 'retry_wait' === $status ? $next : null );
				if ( 'failed_terminal' === $status ) {
					++$out['failed'];
				}
			}
		}

		$out['counts'] = $this->grants->counts();

		return $out;
	}

}
