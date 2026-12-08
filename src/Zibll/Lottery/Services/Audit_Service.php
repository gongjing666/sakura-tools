<?php
/**
 * Writes sanitized audit rows.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Services;

use Throwable;
use Sakura\ImageOptimizer\Zibll\Lottery\Repositories\Audit;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Clock;

/**
 * Sanitization and shape for lottery audit entries.
 */
final class Audit_Service {

	/**
	 * Audit repository.
	 *
	 * @var Audit
	 */
	private Audit $audit;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Store dependencies only.
	 *
	 * @param Audit $audit Audit repository.
	 * @param Clock $clock Clock.
	 */
	public function __construct( Audit $audit, Clock $clock ) {
		$this->audit = $audit;
		$this->clock = $clock;
	}

	/**
	 * Record one audit entry.
	 *
	 * @param string              $event_type Event type.
	 * @param string              $status     success|failed|warning.
	 * @param string              $message    Short message.
	 * @param array<string,mixed> $context    Extra context.
	 * @param string              $uuid       Request UUID, when known.
	 * @param int                 $user_id    User ID, when known.
	 * @return bool
	 */
	public function record( string $event_type, string $status, string $message, array $context = array(), string $uuid = '', int $user_id = 0 ): bool {
		$context_json = empty( $context ) ? '' : ( function_exists( 'wp_json_encode' )
			? wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES )
			: json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );

		$row = array(
			'request_uuid' => substr( (string) $uuid, 0, 36 ),
			'user_id'      => max( 0, $user_id ),
			'event_type'   => substr( preg_replace( '/[^a-z0-9_]/', '', strtolower( $event_type ) ) ?: 'event', 0, 48 ),
			'event_status' => substr( preg_replace( '/[^a-z0-9_]/', '', strtolower( $status ) ) ?: 'unknown', 0, 24 ),
			'message'      => mb_substr( wp_strip_all_tags( $message ), 0, 255 ),
			'context'      => is_string( $context_json ) ? $context_json : '',
			'created_at'   => $this->clock->now(),
		);

		try {
			return false !== $this->audit->insert( $row );
		} catch ( Throwable $exception ) {
			// Audit is best-effort; never mask the operation it describes.
			return false;
		}
	}
}
