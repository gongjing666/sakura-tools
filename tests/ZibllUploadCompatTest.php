<?php
/**
 * Zibll upload compatibility tests.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use Nboke\UserFiles\Services\Zibll_Upload_Compat;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/src/UserFiles/Settings.php';
require_once dirname( __DIR__ ) . '/src/UserFiles/Services/Zibll_Upload_Compat.php';

final class ZibllUploadCompatTest extends TestCase {

	public function test_inactive_theme_has_no_state(): void {
		$this->assertFalse( Zibll_Upload_Compat::is_active() );
		$this->assertNull( Zibll_Upload_Compat::state() );
	}

	public function test_format_rows_uses_theme_ext_mime_pairs(): void {
		$rows  = Zibll_Upload_Compat::format_rows( array( 'video/mp4', 'video/webm', 'image/avif', 'audio/mpeg', 'image/svg+xml' ) );
		$allow = (string) ( $rows[0]['val'] ?? '' );

		$this->assertSame( 'all', $rows[0]['type'] ?? '' );
		$this->assertSame( 'allow', $rows[0]['pattern'] ?? '' );
		$this->assertStringContainsString( 'mp4=video/mp4', $allow );
		$this->assertStringContainsString( 'm4v=video/mp4', $allow );
		$this->assertStringContainsString( 'webm=video/webm', $allow );
		$this->assertStringContainsString( 'avif=image/avif', $allow );
		$this->assertStringContainsString( 'm4a=audio/mpeg', $allow );
		$this->assertStringNotContainsString( 'svg=image/svg+xml', $allow );

		$prohibit = (string) ( $rows[1]['val'] ?? '' );
		$this->assertStringContainsString( 'svg=image/svg+xml', $prohibit );
	}

	public function test_normalize_clamps_size_and_batch(): void {
		$out = Zibll_Upload_Compat::normalize(
			array(
				'zibll_image_default' => '5',
				'zibll_video_admin'   => '0',
				'zibll_file_admin'    => '999999',
				'zibll_batch'         => '120',
			)
		);

		$this->assertSame( 5.0, $out['zibll_image_default'] );
		$this->assertSame( 0.0, $out['zibll_video_admin'] );
		$this->assertSame( 100000.0, $out['zibll_file_admin'] );
		$this->assertSame( 100, $out['zibll_batch'] );
	}

	public function test_normalize_rejects_non_numeric(): void {
		$out = Zibll_Upload_Compat::normalize( array( 'zibll_image_default' => array( '3' ) ) );

		$this->assertTrue( is_wp_error( $out ) );
	}
}
