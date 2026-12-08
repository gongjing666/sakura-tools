<?php
/**
 * Client policy serializer tests.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use Nboke\UserFiles\Settings;
use Nboke\UserFiles\Support\Client_Policy;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/src/UserFiles/Settings.php';
require_once dirname( __DIR__ ) . '/src/UserFiles/Support/Client_Policy.php';

final class UserFilesClientPolicyTest extends TestCase {

	public function test_every_selectable_mime_has_an_extension(): void {
		$missing = array_values( array_diff( array_keys( Settings::type_labels() ), array_keys( Client_Policy::extensions_map() ) ) );

		$this->assertSame( array(), $missing, 'Every selectable MIME must have an extension mapping.' );
	}

	public function test_unknown_mime_is_dropped_instead_of_blank(): void {
		$policy = Client_Policy::build( array( 'allowed_types' => array( 'image/png', 'image/jxl', 'text/plain' ) ) );

		$this->assertSame( array( 'png', 'txt', 'srt' ), $policy['extensions'] );
		$this->assertSame( '.png,.txt,.srt', $policy['accept'] );
		$this->assertNotContains( '', $policy['extensions'] );
	}

	public function test_multi_extension_mime_is_flattened(): void {
		$policy = Client_Policy::build( array( 'allowed_types' => array( 'video/mp4', 'image/jpeg' ) ) );

		$this->assertSame( array( 'mp4', 'm4v', 'jpg', 'jpeg', 'jpe' ), $policy['extensions'] );
	}

	public function test_every_default_type_has_a_label(): void {
		$missing = array_values( array_diff( Settings::default_allowed_types(), array_keys( Settings::type_labels() ) ) );

		$this->assertSame( array(), $missing, 'Every default type must be selectable.' );
	}

	public function test_empty_allow_list_produces_empty_accept(): void {
		$policy = Client_Policy::build( array( 'allowed_types' => array() ) );

		$this->assertSame( array(), $policy['extensions'] );
		$this->assertSame( '', $policy['accept'] );
	}

	public function test_notice_and_limits_travel_with_the_policy(): void {
		$defaults = Settings::defaults();
		$policy   = Client_Policy::build( $defaults );

		$this->assertSame( Settings::NOTICE_VERSION, $policy['notice_version'] );
		$this->assertSame( Settings::reference_notice_text(), $policy['notice_text'] );
		$this->assertSame( (int) $defaults['max_file_bytes'], $policy['max_file_bytes'] );
		$this->assertStringStartsWith( '.', $policy['accept'] );
	}
}
