<?php
/**
 * WP-CLI operations for the lottery.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Support;

use Sakura\ImageOptimizer\Support\Boundary;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;

/**
 * wp sakura-lottery recover|grants.
 */
final class Cli {

	/**
	 * Register commands when WP-CLI is present.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		\WP_CLI::add_command( 'sakura-lottery recover', array( __CLASS__, 'recover' ) );
		\WP_CLI::add_command( 'sakura-lottery grants', array( __CLASS__, 'grants' ) );
		\WP_CLI::add_command( 'sakura-lottery preflight', array( __CLASS__, 'preflight' ) );
		\WP_CLI::add_command( 'sakura-lottery import-options', array( __CLASS__, 'import_options' ) );
		\WP_CLI::add_command( 'sakura-lottery import-pools', array( __CLASS__, 'import_pools' ) );
		\WP_CLI::add_command( 'sakura-lottery snapshot', array( __CLASS__, 'snapshot' ) );
		\WP_CLI::add_command( 'sakura-lottery verify', array( __CLASS__, 'verify' ) );
	}

	/**
	 * Recover abandoned admitted requests.
	 *
	 * @param array<int,string>    $args  Positional args.
	 * @param array<string,string> $assoc Assoc args.
	 * @return void
	 */
	public static function recover( array $args, array $assoc ): void {
		Boundary::cli( 'lottery/cli/recover', static fn() => self::recover_command( $args, $assoc ) );
	}

	/**
	 * Execute the recover command body.
	 *
	 * @param array<int,string>    $args  Positional args.
	 * @param array<string,string> $assoc Assoc args.
	 */
	private static function recover_command( array $args, array $assoc ): void {
		global $wpdb;

		$limit = isset( $assoc['limit'] ) ? max( 1, (int) $assoc['limit'] ) : 20;
		$age   = isset( $assoc['age'] ) ? max( 1, (int) $assoc['age'] ) : 120;
		$out   = Context::create( $wpdb )->recovery_service()->recover( $limit, $age );
		\WP_CLI::success( (string) wp_json_encode( $out ) );
	}


	/**
	 * Print the cutover inspection snapshot.
	 *
	 * @param array<int,string>    $args  Args.
	 * @param array<string,string> $assoc Assoc args.
	 * @return void
	 */
	public static function preflight( array $args, array $assoc ): void {
		Boundary::cli( 'lottery/cli/preflight', static fn() => self::preflight_command( $args, $assoc ) );
	}

	/**
	 * Execute the preflight command body.
	 *
	 * @param array<int,string>    $args  Args.
	 * @param array<string,string> $assoc Assoc args.
	 */
	private static function preflight_command( array $args, array $assoc ): void {
		unset( $args, $assoc );
		global $wpdb;

		\WP_CLI::line( (string) wp_json_encode( Context::create( $wpdb )->migration_service()->inspect(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Map legacy lottery options into the new option.
	 *
	 * @param array<int,string>    $args  Args.
	 * @param array<string,string> $assoc Assoc args.
	 * @return void
	 */
	public static function import_options( array $args, array $assoc ): void {
		Boundary::cli( 'lottery/cli/import-options', static fn() => self::import_options_command( $args, $assoc ) );
	}

	/**
	 * Execute the import-options command body.
	 *
	 * @param array<int,string>    $args  Args.
	 * @param array<string,string> $assoc Assoc args.
	 */
	private static function import_options_command( array $args, array $assoc ): void {
		unset( $args );
		global $wpdb;

		$apply = isset( $assoc['apply'] ) && 'false' !== (string) $assoc['apply'];
		$out   = Context::create( $wpdb )->migration_service()->import_options( $apply );
		if ( is_wp_error( $out ) ) {
			\WP_CLI::error( $out->get_error_message() );
		}

		\WP_CLI::success( (string) wp_json_encode( array( 'legacy_keys' => $out['legacy_lottery_keys'], 'mapped_keys' => $out['mapped_keys'], 'applied' => $out['applied'] ) ) );
	}

	/**
	 * Copy legacy per-game pools into the shared pool.
	 *
	 * @param array<int,string>    $args  Args.
	 * @param array<string,string> $assoc Assoc args.
	 * @return void
	 */
	public static function import_pools( array $args, array $assoc ): void {
		Boundary::cli( 'lottery/cli/import-pools', static fn() => self::import_pools_command( $args, $assoc ) );
	}

	/**
	 * Execute the import-pools command body.
	 *
	 * @param array<int,string>    $args  Args.
	 * @param array<string,string> $assoc Assoc args.
	 */
	private static function import_pools_command( array $args, array $assoc ): void {
		unset( $args );
		global $wpdb;

		$apply = isset( $assoc['apply'] ) && 'false' !== (string) $assoc['apply'];
		$out   = Context::create( $wpdb )->migration_service()->import_legacy_pools( $apply );
		if ( is_wp_error( $out ) ) {
			\WP_CLI::error( $out->get_error_message() );
		}

		\WP_CLI::success( (string) wp_json_encode( $out ) );
	}

	/**
	 * Publish a fresh probability snapshot.
	 *
	 * @param array<int,string>    $args  Args.
	 * @param array<string,string> $assoc Assoc args.
	 * @return void
	 */
	public static function snapshot( array $args, array $assoc ): void {
		Boundary::cli( 'lottery/cli/snapshot', static fn() => self::snapshot_command( $args, $assoc ) );
	}

	/**
	 * Execute the snapshot command body.
	 *
	 * @param array<int,string>    $args  Args.
	 * @param array<string,string> $assoc Assoc args.
	 */
	private static function snapshot_command( array $args, array $assoc ): void {
		unset( $args, $assoc );
		global $wpdb;

		$out = Context::create( $wpdb )->migration_service()->publish_snapshot( 0 );
		if ( is_wp_error( $out ) ) {
			\WP_CLI::error( $out->get_error_message() );
		}

		\WP_CLI::success( (string) wp_json_encode( $out ) );
	}

	/**
	 * Post-cutover acceptance checks.
	 *
	 * @param array<int,string>    $args  Args.
	 * @param array<string,string> $assoc Assoc args.
	 * @return void
	 */
	public static function verify( array $args, array $assoc ): void {
		Boundary::cli( 'lottery/cli/verify', static fn() => self::verify_command( $args, $assoc ) );
	}

	/**
	 * Execute the verify command body.
	 *
	 * @param array<int,string>    $args  Args.
	 * @param array<string,string> $assoc Assoc args.
	 */
	private static function verify_command( array $args, array $assoc ): void {
		unset( $args, $assoc );
		global $wpdb;

		$out = Context::create( $wpdb )->migration_service()->verify();
		if ( $out['pass'] ) {
			\WP_CLI::success( 'lottery cutover checks passed' );
			return;
		}

		\WP_CLI::error( 'checks failed: ' . (string) wp_json_encode( array_filter( $out['checks'], static fn( $ok ) => ! $ok ) ) );
	}

	/**
	 * Run the grant worker once.
	 *
	 * @param array<int,string>    $args  Positional args.
	 * @param array<string,string> $assoc Assoc args.
	 * @return void
	 */
	public static function grants( array $args, array $assoc ): void {
		Boundary::cli( 'lottery/cli/grants', static fn() => self::grants_command( $args, $assoc ) );
	}

	/**
	 * Execute the grants command body.
	 *
	 * @param array<int,string>    $args  Positional args.
	 * @param array<string,string> $assoc Assoc args.
	 */
	private static function grants_command( array $args, array $assoc ): void {
		global $wpdb;

		$limit = isset( $assoc['limit'] ) ? max( 1, (int) $assoc['limit'] ) : 20;
		$out   = Context::create( $wpdb )->grant_service()->process( $limit );
		\WP_CLI::success( (string) wp_json_encode( $out ) );
	}
}
