<?php
/**
 * Registers plugin REST routes with the shared outermost boundary.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps every route callback and permission callback with Boundary.
 *
 * The event context is derived from the namespace and route pattern, so new
 * routes stay covered without hand-written operation names:
 * `sakura-tools/v1/storage/sync/scan` becomes `s3/rest/sync-scan`.
 */
final class Rest_Route {

	/**
	 * Register one route with guarded callbacks.
	 *
	 * @param string               $route_namespace Route namespace.
	 * @param string               $route     Route pattern.
	 * @param array<int|string, mixed> $args  Route arguments.
	 * @param bool                 $override  Whether to override an existing route.
	 * @return void
	 */
	public static function register( string $route_namespace, string $route, array $args = array(), bool $override = false ): void {
		$context = self::context( $route_namespace, $route );
		$args    = self::guard_endpoints( $args, $context );

		if ( $override ) {
			register_rest_route( $route_namespace, $route, $args, true );

			return;
		}

		register_rest_route( $route_namespace, $route, $args );
	}

	/**
	 * Build the stable boundary context for a namespace and route pattern.
	 *
	 * @param string $route_namespace Route namespace.
	 * @param string $route     Route pattern.
	 * @return string
	 */
	public static function context( string $route_namespace, string $route ): string {
		$path     = trim( $route, '/' );
		$segments = '' === $path ? array() : explode( '/', $path );
		$module   = 'admin-page';
		$skip     = 0;
		$prefix   = '';

		if ( 'sufm/v1' === $route_namespace ) {
			$module = 'user-files';
		} elseif ( 'sakura-tools/v1' === $route_namespace ) {
			$first = $segments[0] ?? '';

			if ( 'system' === $first ) {
				$module = 'system-settings';
				$skip   = 1;
			} elseif ( 'pages' === $first ) {
				$module = 'admin-page';
				$skip   = 1;
			} elseif ( 'image' === $first ) {
				$module = 'image';
				$skip   = 1;
			} elseif ( 'storage' === $first ) {
				$module = 's3';
				$skip   = 1;
			} elseif ( 'media' === $first ) {
				$module = 'user-files';
			} elseif ( 'lottery' === $first ) {
				$module = 'lottery';
				$skip   = 1;
			} elseif ( 'zibll' === $first ) {
				if ( 'lottery' === ( $segments[1] ?? '' ) ) {
					$module = 'lottery';
					$skip   = 2;
					$prefix = 'admin-';
				} else {
					$module = 'zibll';
					$skip   = 1;
				}
			}
		}

		$remaining = array_slice( $segments, $skip );
		$operation = self::operation( $remaining );

		if ( '' === $operation ) {
			$operation = self::operation( $segments );
		}

		if ( '' === $operation ) {
			$operation = $module;
		}

		if ( '' !== $prefix && 0 !== strpos( $operation, $prefix ) ) {
			$operation = $prefix . $operation;
		}

		return $module . '/rest/' . $operation;
	}

	/**
	 * Wrap every endpoint callback and permission callback.
	 *
	 * @param array<int|string, mixed> $args Route arguments.
	 * @param string               $context Boundary context.
	 * @return array<int|string, mixed>
	 */
	private static function guard_endpoints( array $args, string $context ): array {
		if ( array() === $args ) {
			return $args;
		}

		/*
		 * A single endpoint is identified the same way WordPress does it.
		 * A list may also carry route-option keys, which must pass through.
		 */
		if ( isset( $args['callback'] ) || isset( $args['methods'] ) ) {
			return self::guard_endpoint( $args, $context );
		}

		foreach ( $args as $index => $endpoint ) {
			if ( is_int( $index ) && is_array( $endpoint ) ) {
				$args[ $index ] = self::guard_endpoint( $endpoint, $context );
			}
		}

		return $args;
	}

	/**
	 * Wrap one endpoint array.
	 *
	 * @param array<int|string, mixed> $endpoint Endpoint arguments.
	 * @param string               $context  Boundary context.
	 * @return array<int|string, mixed>
	 */
	private static function guard_endpoint( array $endpoint, string $context ): array {
		if ( isset( $endpoint['callback'] ) && is_callable( $endpoint['callback'] ) ) {
			$endpoint['callback'] = Boundary::rest( $context, $endpoint['callback'] );
		}

		if ( isset( $endpoint['permission_callback'] ) && is_callable( $endpoint['permission_callback'] ) ) {
			$endpoint['permission_callback'] = Boundary::rest_permission( $context, $endpoint['permission_callback'] );
		}

		return $endpoint;
	}

	/**
	 * Turn static route segments into a lowercase operation id.
	 *
	 * Regex placeholders such as `(?P<id>\d+)` are dropped; the actual request
	 * route still lands in the log details.
	 *
	 * @param array<int, string> $segments Route segments.
	 * @return string
	 */
	private static function operation( array $segments ): string {
		$kept = array();

		foreach ( $segments as $segment ) {
			if ( '' === $segment || false !== strpos( $segment, '(' ) || false !== strpos( $segment, '[' ) || false !== strpos( $segment, '?' ) ) {
				continue;
			}

			$kept[] = strtolower( $segment );
		}

		$operation = implode( '-', $kept );
		$operation = (string) preg_replace( '/[^a-z0-9-]+/', '-', $operation );

		return trim( $operation, '-' );
	}
}
