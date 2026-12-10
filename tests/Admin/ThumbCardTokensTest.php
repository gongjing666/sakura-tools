<?php
/**
 * Thumbnail card descriptors that the layout contract depends on.
 *
 * 03 §10.2.2: a card asks for its column count through the payload (`cols`),
 * and 03 §10.2.5: every number control declares its unit. The thumbnail tab
 * uses both: the scene card puts its three dropdowns side by side and the size
 * table shows px / px / per-cent next to the numbers.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Admin\App_Manifest;

final class ThumbCardTokensTest extends TestCase {

	/**
	 * Cards keyed by id, from the payload the island boots with.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function cards(): array {
		$payload = App_Manifest::payload( 'image-thumb' );

		self::assertIsArray( $payload );

		$cards = array();

		foreach ( (array) $payload['cards'] as $card ) {
			$cards[ (string) $card['id'] ] = (array) $card;
		}

		return $cards;
	}

	public function test_scene_card_asks_for_three_columns(): void {
		$cards = $this->cards();

		self::assertSame( 3, (int) $cards['scenes']['cols'], 'The three scene dropdowns must share one row (03 §10.2.2).' );
		self::assertCount( 3, (array) $cards['scenes']['fields'], 'The scene card owns exactly three fields.' );
	}

	public function test_size_grid_declares_its_units(): void {
		$cards = $this->cards();
		$field = (array) $cards['sizes']['fields'][0];

		self::assertSame( 'size-grid', $field['type'] );
		self::assertSame(
			array(
				'width'   => 'px',
				'height'  => 'px',
				'quality' => '%',
			),
			(array) $field['units'],
			'Width and height are pixels, quality is a percentage (03 §10.2.5).'
		);
	}
}
