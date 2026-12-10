<?php
/**
 * Kickers are ASCII only (03 §10.2.1).
 *
 * A kicker leans on `text-transform: uppercase` to read as a small-caps label.
 * Chinese does not uppercase: the same markup turns into a 10.5px paragraph
 * that competes with the card title instead of sitting above it. CSS cannot
 * tell the two apart, so the guard lives here and fails the suite instead of
 * shipping a kicker nobody can read as a kicker.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Every `'kicker' => '…'` literal under src/ has to be ASCII.
 */
final class CardKickerTest extends TestCase {

	/**
	 * Fail with a file:line list when a kicker carries non-ASCII characters.
	 *
	 * @return void
	 */
	public function test_kickers_are_ascii(): void {
		$root    = dirname( __DIR__, 2 );
		$pattern = "/'kicker'\s*=>\s*(?:__\(\s*)?'([^']*)'/";
		$allow   = '/^[A-Za-z0-9 &\.\-\/]+$/';
		$bad     = array();

		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $files as $file ) {
			if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() ) {
				continue;
			}

			$lines = file( $file->getPathname() );

			if ( ! is_array( $lines ) ) {
				continue;
			}

			foreach ( $lines as $index => $line ) {
				if ( 1 !== preg_match( $pattern, $line, $match ) ) {
					continue;
				}

				if ( 1 === preg_match( $allow, $match[1] ) ) {
					continue;
				}

				$bad[] = str_replace( $root . '/', '', $file->getPathname() ) . ':' . ( $index + 1 ) . ' ' . $match[1];
			}
		}

		$this->assertSame( array(), $bad, 'Kicker must be ASCII only (03 §10.2.1): ' . implode( ', ', $bad ) );
	}

	/**
	 * Guard the guard: the scan has to find kickers, otherwise a broken pattern
	 * would make the assertion above pass forever.
	 *
	 * @return void
	 */
	public function test_scan_finds_kickers(): void {
		$root  = dirname( __DIR__, 2 );
		$found = 0;

		$relatives = array(
			'src/Zibll/Lottery/Admin/Rules_Payload.php',
			'src/Zibll/Lottery/Admin/Pools_Payload.php',
			'src/UserFiles/Admin/Space_Cards.php',
		);

		foreach ( $relatives as $relative ) {
			$contents = (string) file_get_contents( $root . '/' . $relative );
			$found   += (int) preg_match_all( "/'kicker'\s*=>/", $contents );
		}

		$this->assertGreaterThan( 5, $found );
	}
}
