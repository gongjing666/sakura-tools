<?php
/**
 * Outermost runtime boundaries for every plugin surface.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Support;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Catches unexpected throwables at the outermost runtime boundary.
 *
 * Every guard records exactly one searchable reference through Error_Logger and
 * returns the response shape expected by that surface. Inner services keep
 * throwing or returning failure objects; they do not log.
 */
final class Boundary {

	/**
	 * Nesting depth of request and command boundaries.
	 *
	 * A worker rethrows while a request or CLI command boundary is active so
	 * the outermost boundary owns the single log record. Background workers
	 * record their own failures because no request boundary wraps them.
	 *
	 * @var int
	 */
	private static int $depth = 0;

	/**
	 * Guard a REST route callback.
	 *
	 * @param string   $context  `<module>/rest/<operation>`.
	 * @param callable $callback Route callback.
	 * @return callable
	 */
	public static function rest( string $context, callable $callback ): callable {
		return static function ( ...$args ) use ( $context, $callback ) {
			self::$depth++;

			try {
				return $callback( ...$args );
			} catch ( \Throwable $error ) {
				$reference = Error_Logger::exception(
					$context,
					$error,
					self::rest_details( $args[0] ?? null )
				);

				return new WP_Error(
					self::rest_error_code( $context ),
					sprintf(
						/* translators: %s: searchable error reference. */
						__( '操作失败，请查看站点错误日志。错误编号：%s', 'sakura-imgopt' ),
						$reference
					),
					array(
						'status'    => 500,
						'reference' => $reference,
					)
				);
			} finally {
				self::$depth--;
			}
		};
	}

	/**
	 * Guard a REST permission callback.
	 *
	 * A thrown permission check means the security boundary itself failed; the
	 * request answers 500 with a reference instead of turning into a PHP fatal.
	 *
	 * @param string   $context  `<module>/rest/<operation>`.
	 * @param callable $callback Permission callback.
	 * @return callable
	 */
	public static function rest_permission( string $context, callable $callback ): callable {
		return static function ( ...$args ) use ( $context, $callback ) {
			self::$depth++;

			try {
				return $callback( ...$args );
			} catch ( \Throwable $error ) {
				$reference = Error_Logger::exception(
					$context,
					$error,
					self::rest_details( $args[0] ?? null ) + array( 'phase' => 'permission' )
				);

				return new WP_Error(
					self::rest_error_code( $context, 'permission_failed' ),
					sprintf(
						/* translators: %s: searchable error reference. */
						__( '权限检查失败，请查看站点错误日志。错误编号：%s', 'sakura-imgopt' ),
						$reference
					),
					array(
						'status'    => 500,
						'reference' => $reference,
					)
				);
			} finally {
				self::$depth--;
			}
		};
	}

	/**
	 * Guard a `rest_api_init` route registration callback.
	 *
	 * A broken registration must not abort every other route on the request, so
	 * the failure is recorded and the remaining hooks continue.
	 *
	 * @param string   $context  `<module>/rest/register-routes`.
	 * @param callable $callback Registration callback.
	 * @return callable
	 */
	public static function rest_registration( string $context, callable $callback ): callable {
		return static function ( ...$args ) use ( $context, $callback ) {
			self::$depth++;

			try {
				return $callback( ...$args );
			} catch ( \Throwable $error ) {
				Error_Logger::exception(
					$context,
					$error,
					array(
						'hook' => 'rest_api_init',
						'user' => self::user_id(),
					)
				);

				return null;
			} finally {
				self::$depth--;
			}
		};
	}

	/**
	 * Guard one admin-ajax handler.
	 *
	 * @param string   $context  `<module>/ajax/<operation>`.
	 * @param callable $callback AJAX callback.
	 * @return callable
	 */
	public static function ajax( string $context, callable $callback ): callable {
		return static function ( ...$args ) use ( $context, $callback ) {
			self::$depth++;

			try {
				return $callback( ...$args );
			} catch ( \Throwable $error ) {
				$reference = Error_Logger::exception(
					$context,
					$error,
					self::channel_details()
				);

				self::send_ajax_failure( $reference );

				return null;
			} finally {
				self::$depth--;
			}
		};
	}

	/**
	 * Guard one admin-post handler.
	 *
	 * Handlers use redirects, CSV, file streams and plain HTML; the shared
	 * fallback is a 500 error page with the reference instead of a fatal.
	 *
	 * @param string   $context  `<module>/admin/post-<operation>`.
	 * @param callable $callback admin-post callback.
	 * @return callable
	 */
	public static function admin_post( string $context, callable $callback ): callable {
		return static function ( ...$args ) use ( $context, $callback ) {
			self::$depth++;

			try {
				return $callback( ...$args );
			} catch ( \Throwable $error ) {
				$reference = Error_Logger::exception(
					$context,
					$error,
					self::channel_details()
				);

				self::die_page( $reference );

				return null;
			} finally {
				self::$depth--;
			}
		};
	}

	/**
	 * Guard one WordPress page renderer callback.
	 *
	 * @param string               $context  `<module>/admin/render`.
	 * @param callable             $callback Renderer callback.
	 * @param array<string, mixed> $details  Safe diagnostic context.
	 * @return void
	 */
	public static function admin( string $context, callable $callback, array $details = array() ): void {
		self::$depth++;

		try {
			$callback();
		} catch ( \Throwable $error ) {
			$reference = Error_Logger::exception(
				$context,
				$error,
				$details + array( 'user' => self::user_id() )
			);

			self::die_page( $reference );
		} finally {
			self::$depth--;
		}
	}

	/**
	 * Guard one WP-CLI command body.
	 *
	 * Expected validation failures already call WP_CLI::error() before reaching
	 * this guard; an escaped throwable is logged and reported with a reference.
	 *
	 * @param string   $context  `<module>/cli/<operation>`.
	 * @param callable $callback Command body.
	 * @return void
	 */
	public static function cli( string $context, callable $callback ): void {
		self::$depth++;

		try {
			$callback();
		} catch ( \Throwable $error ) {
			if ( self::is_cli_exit( $error ) ) {
				throw $error;
			}

			$reference = Error_Logger::exception(
				$context,
				$error,
				array( 'user' => self::user_id() )
			);

			if ( ! class_exists( '\\WP_CLI' ) ) {
				throw $error;
			}

			\WP_CLI::error(
				sprintf(
					/* translators: %s: searchable error reference. */
					__( '命令执行失败，请查看站点错误日志。错误编号：%s', 'sakura-imgopt' ),
					$reference
				)
			);
		} finally {
			self::$depth--;
		}
	}

	/**
	 * Guard one cron callback.
	 *
	 * The guard does not increase the request depth: a worker invoked by the
	 * scheduled hook remains the boundary that records its own failure.
	 *
	 * @param string   $context  `<module>/cron/<operation>`.
	 * @param callable $callback Cron callback.
	 * @return callable
	 */
	public static function cron( string $context, callable $callback ): callable {
		return static function ( ...$args ) use ( $context, $callback ) {
			try {
				return $callback( ...$args );
			} catch ( \Throwable $error ) {
				Error_Logger::exception(
					$context,
					$error,
					array(
						'hook' => self::current_action(),
						'user' => self::user_id(),
					)
				);

				return null;
			}
		};
	}

	/**
	 * Guard one worker entry.
	 *
	 * Background invocations record the failure and return the caller's safe
	 * fallback. When a REST, AJAX, admin or CLI boundary is already active the
	 * throwable is rethrown without logging, so that boundary owns the record.
	 *
	 * @param string   $context  `<module>/worker/<operation>`.
	 * @param callable $callback Worker entry body.
	 * @param mixed    $fallback Value returned when the background worker fails.
	 * @return mixed
	 */
	public static function worker( string $context, callable $callback, mixed $fallback = null ): mixed {
		try {
			return $callback();
		} catch ( \Throwable $error ) {
			if ( self::$depth > 0 ) {
				throw $error;
			}

			$details = array( 'user' => self::user_id() );
			$hook    = self::current_action();

			if ( '' !== $hook ) {
				$details['hook'] = $hook;
			}

			Error_Logger::exception( $context, $error, $details );

			return $fallback;
		}
	}

	/**
	 * Guard a non-admin HTTP endpoint callback (for example the Prometheus init path).
	 *
	 * @param string        $context  `<module>/frontend/<operation>`.
	 * @param callable      $callback Endpoint callback.
	 * @param callable|null $failure  Optional failure responder receiving the reference.
	 * @return callable
	 */
	public static function frontend( string $context, callable $callback, ?callable $failure = null ): callable {
		return static function ( ...$args ) use ( $context, $callback, $failure ) {
			self::$depth++;

			try {
				return $callback( ...$args );
			} catch ( \Throwable $error ) {
				$reference = Error_Logger::exception(
					$context,
					$error,
					self::request_details()
				);

				if ( null !== $failure ) {
					$failure( $reference );
				}

				return null;
			} finally {
				self::$depth--;
			}
		};
	}

	/**
	 * Emit the shared AJAX failure envelope.
	 *
	 * @param string $reference Searchable error reference.
	 * @return void
	 */
	private static function send_ajax_failure( string $reference ): void {
		if ( ! function_exists( 'wp_send_json_error' ) ) {
			return;
		}

		wp_send_json_error(
			array(
				'message'   => sprintf(
					/* translators: %s: searchable error reference. */
					__( '操作失败，请查看站点错误日志。错误编号：%s', 'sakura-imgopt' ),
					$reference
				),
				'reference' => $reference,
			),
			500
		);
	}

	/**
	 * Emit the shared HTML failure page.
	 *
	 * @param string $reference Searchable error reference.
	 * @return void
	 */
	private static function die_page( string $reference ): void {
		if ( ! function_exists( 'wp_die' ) ) {
			return;
		}

		wp_die(
			esc_html(
				sprintf(
					/* translators: %s: searchable error reference. */
					__( '页面加载失败，请查看站点错误日志。错误编号：%s', 'sakura-imgopt' ),
					$reference
				)
			),
			esc_html__( '页面加载失败', 'sakura-imgopt' ),
			array( 'response' => 500 )
		);
	}

	/**
	 * Build the safe context for a REST request.
	 *
	 * @param mixed $request REST request, when available.
	 * @return array<string, mixed>
	 */
	private static function rest_details( $request ): array {
		$details = array(
			'route'  => '',
			'method' => '',
			'user'   => self::user_id(),
		);

		if ( is_object( $request ) ) {
			if ( method_exists( $request, 'get_route' ) ) {
				$details['route'] = (string) $request->get_route();
			}

			if ( method_exists( $request, 'get_method' ) ) {
				$details['method'] = (string) $request->get_method();
			}
		}

		return $details;
	}

	/**
	 * Build the safe context for an HTTP hook (AJAX or admin-post).
	 *
	 * @return array<string, mixed>
	 */
	private static function channel_details(): array {
		$details = array( 'user' => self::user_id() );
		$action  = self::current_action();

		if ( '' !== $action ) {
			$details['action'] = $action;
		}

		return $details;
	}

	/**
	 * Build the safe context for a front-end request.
	 *
	 * @return array<string, mixed>
	 */
	private static function request_details(): array {
		$details = array( 'user' => self::user_id() );
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : '';

		if ( '' !== $method ) {
			$details['method'] = $method;
		}

		return $details;
	}

	/**
	 * Current WordPress user id, or 0 outside WordPress.
	 *
	 * @return int
	 */
	private static function user_id(): int {
		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}

	/**
	 * Current WordPress action, or an empty string in unit tests.
	 *
	 * @return string
	 */
	private static function current_action(): string {
		return function_exists( 'current_action' ) ? (string) current_action() : '';
	}

	/**
	 * Whether WP-CLI used an exception to end the command as expected.
	 *
	 * The check is isolated here so PHPStan does not narrow the rethrown value
	 * to a class that only exists inside a WP-CLI runtime.
	 *
	 * @param \Throwable $error Caught throwable.
	 * @return bool
	 */
	private static function is_cli_exit( \Throwable $error ): bool {
		return class_exists( 'WP_CLI\\ExitException' ) && is_a( $error, 'WP_CLI\\ExitException' );
	}

	/**
	 * Build a stable WP_Error code from a boundary context.
	 *
	 * @param string $context Boundary context.
	 * @param string $suffix  Error suffix.
	 * @return string
	 */
	private static function rest_error_code( string $context, string $suffix = 'failed' ): string {
		$parts     = explode( '/', $context );
		$module    = isset( $parts[0] ) ? $parts[0] : 'plugin';
		$operation = '';

		if ( isset( $parts[2] ) ) {
			$operation = implode( '_', array_slice( $parts, 2 ) );
		} elseif ( isset( $parts[1] ) ) {
			$operation = $parts[1];
		}

		$code = 'sakura_' . $module . '_' . ( '' !== $operation ? $operation . '_' : '' ) . $suffix;
		$code = (string) preg_replace( '/[^A-Za-z0-9_]+/', '_', $code );

		return trim( strtolower( $code ), '_' );
	}
}
