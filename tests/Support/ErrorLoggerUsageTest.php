<?php
/**
 * The plugin-wide direct `error_log()` boundary.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;

final class ErrorLoggerUsageTest extends TestCase {

	/**
	 * PHP files below `src/` that call `error_log()` directly.
	 *
	 * @return array<int,string>
	 */
	private function direct_callers(): array {
		$root    = dirname( __DIR__, 2 ) . '/src';
		$matches = array();
		$files   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $files as $file ) {
			if ( ! $file->isFile() || 'php' !== $file->getExtension() ) {
				continue;
			}

			$source = (string) file_get_contents( $file->getPathname() );
			if ( preg_match( '/(?<![A-Za-z0-9_])error_log\s*\(/', $source ) ) {
				$matches[] = str_replace( dirname( __DIR__, 2 ) . '/', '', $file->getPathname() );
			}
		}

		sort( $matches );

		return $matches;
	}

	public function test_only_the_shared_logger_calls_error_log_directly(): void {
		self::assertSame( array( 'src/Support/Error_Logger.php' ), $this->direct_callers() );
	}

	public function test_folder_transaction_uses_the_recovered_warning_channel(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/UserFiles/Repositories/Folders.php' );

		self::assertStringContainsString( 'use Sakura\ImageOptimizer\Support\Error_Logger;', $source );
		self::assertStringContainsString( "Error_Logger::recovered(\n\t\t\t\t'user-files/repository/folder-transaction'", $source );
		self::assertStringNotContainsString( "error_log( 'sufm folder write failed", $source );
	}

	public function test_s3_log_is_documented_as_a_debug_compatibility_channel(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/S3/Log.php' );

		self::assertStringContainsString( 'Legacy S3 debug / compatibility channel.', $source );
		self::assertStringContainsString( 'This is not the plugin\'s production error logger.', $source );
		self::assertStringContainsString( 'Support\Error_Logger', $source );
	}
}
