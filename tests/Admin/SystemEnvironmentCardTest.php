<?php
/**
 * The merged environment diagnosis card.
 *
 * The four former cards repeated PHP, WordPress, memory, upload, image engine,
 * WebP, AVIF, OPcache, Imagick and GD in more than one place. This locks the
 * de-duplicated information architecture at the payload boundary so a later
 * card split cannot silently bring the copies back.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Admin\App_Manifest;

final class SystemEnvironmentCardTest extends TestCase {

	/**
	 * The merged card, taken from the payload the island boots with.
	 *
	 * @return array<string,mixed>
	 */
	private function card(): array {
		$payload = App_Manifest::payload( 'system-settings' );

		self::assertIsArray( $payload );

		foreach ( (array) $payload['cards'] as $candidate ) {
			if ( 'environment' === $candidate['id'] ) {
				return (array) $candidate;
			}
		}

		self::fail( 'The system payload no longer carries the merged environment card.' );
	}

	public function test_the_four_groups_live_in_one_full_width_card(): void {
		$card = $this->card();

		self::assertSame( 'composite', $card['shape'] );
		self::assertSame( array( 1, 1, 12 ), array_map( 'intval', (array) $card['placement'] ) );
		self::assertSame(
			array( 'runtime', 'image', 'checks', 'extensions' ),
			array_keys( (array) $card['groups'] )
		);
	}

	public function test_runtime_and_image_values_are_not_repeated_as_check_rows(): void {
		$groups = (array) $this->card()['groups'];
		$issues = (array) $groups['checks']['rows'];

		self::assertSame(
			array(),
			array_filter(
				$issues,
				static fn( array $row ): bool => array_key_exists( 'value', $row )
			),
			'Actionable check rows must not repeat the current value owned by another group.'
		);

		foreach ( $issues as $row ) {
			self::assertNotSame( 'ok', $row['tone'], 'Passing checks belong in the KPI total, not the issue list.' );
		}
	}

	public function test_image_capabilities_and_extensions_do_not_repeat_each_other(): void {
		$groups     = (array) $this->card()['groups'];
		$image_rows = array_column( (array) $groups['image']['rows'], 'label' );
		$extensions = array_column( (array) $groups['extensions']['items'], 'name' );

		self::assertSame( array( 'Imagick', 'GD', '支持格式' ), $image_rows );
		self::assertNotContains( 'Imagick', $extensions );
		self::assertNotContains( 'GD', $extensions );
		self::assertNotContains( 'WebP', $image_rows, 'WebP belongs to the one format row.' );
		self::assertNotContains( 'AVIF', $image_rows, 'AVIF belongs to the one format row.' );
	}
}
