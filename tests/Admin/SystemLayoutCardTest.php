<?php
/**
 * Layout card field descriptors.
 *
 * 03 §10.2.4 / §10.2.5: every number control sizes by content (width=fit) and
 * declares its unit; the layout card is the first screen where all five
 * numbers carry the same "px" unit.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Admin\App_Manifest;

final class SystemLayoutCardTest extends TestCase {

	/**
	 * The card, taken from the same payload the island boots with.
	 *
	 * @return array<string,mixed>
	 */
	private function card(): array {
		$payload = App_Manifest::payload( 'system-settings' );

		self::assertIsArray( $payload );

		foreach ( (array) $payload['cards'] as $candidate ) {
			if ( 'layout' === $candidate['id'] ) {
				return (array) $candidate;
			}
		}

		self::fail( 'The system payload no longer carries the layout card.' );
	}

	public function test_every_number_control_is_content_sized_and_has_a_unit(): void {
		$numbers = 0;

		foreach ( (array) $this->card()['fields'] as $field ) {
			if ( 'number' === $field['type'] ) {
				++$numbers;
				self::assertSame( 'fit', $field['width'], $field['key'] . ' must size by content (03 §10.2.4).' );
				self::assertSame( 'px', $field['unit'], $field['key'] . ' must declare its unit (03 §10.2.5).' );
				self::assertStringNotContainsString(
					' px',
					(string) $field['hint'],
					$field['key'] . ' hint must not repeat the unit the control already shows.'
				);
			}

			if ( 'select' === $field['type'] ) {
				self::assertSame( 'fit', $field['width'], $field['key'] . ' must size by content (03 §10.2.4).' );
			}
		}

		self::assertSame( 5, $numbers, 'The layout card owns five number controls.' );
	}
}
