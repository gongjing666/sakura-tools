<?php
/**
 * Storage card layout descriptors.
 *
 * The monitoring card is a custom two-panel composite: its body lives in
 * prometheus/alert, not `fields`, so Layout::shape() would read it as unknown
 * and leave it half-width. Declaring composite makes Layout::plan() give it a
 * full row. The connection card narrows short fields and caps URLs at 560px,
 * and the resilience selects size to their content.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Admin\App_Manifest;
use Sakura\ImageOptimizer\Admin\Layout;

final class StorageCardsTest extends TestCase {

	/**
	 * Previous $wpdb double.
	 *
	 * @var mixed
	 */
	private $previous_wpdb;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['sakura_test_options'] = array();
		$GLOBALS['sakura_test_can']     = true;

		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']     = new StorageCards_Wpdb();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                = $this->previous_wpdb;
		$GLOBALS['sakura_test_options'] = array();
		$GLOBALS['sakura_test_can']     = true;

		parent::tearDown();
	}

	/**
	 * Cards keyed by id, from the payload the island boots with.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function cards(): array {
		$payload = App_Manifest::payload( 'storage-connection' );

		self::assertIsArray( $payload );

		$cards = array();

		foreach ( (array) $payload['cards'] as $card ) {
			$cards[ (string) $card['id'] ] = (array) $card;
		}

		return $cards;
	}

	public function test_monitoring_card_gets_a_full_row(): void {
		$cards = $this->cards();

		self::assertSame( 'composite', Layout::shape( $cards['monitoring'] ) );

		$plan = Layout::plan( 's3', array_values( $cards ) );

		self::assertSame( 1, (int) $plan['monitoring'][1] );
		self::assertSame( 12, (int) $plan['monitoring'][2] );

		// The card before it can no longer pair with it, so that one ends up
		// full-width too; that is the documented consequence of the pairing rule.
		self::assertSame( 12, (int) $plan['upload-metrics'][2] );
	}

	public function test_connection_fields_use_content_widths(): void {
		$fields = (array) $this->cards()['connection']['fields'];

		foreach ( array( 'profileName', 'bucket', 'region' ) as $key ) {
			self::assertSame( 'short', $fields[ $key ]['width'], $key . ' must cap at 360px (03 §10.2.4).' );
		}

		foreach ( array( 'endpoint', 'uploadPath', 'uploadUrlPath', 'key', 'secret' ) as $key ) {
			self::assertSame( 'url', $fields[ $key ]['width'], $key . ' must cap at 560px (03 §10.2.4).' );
		}

		foreach ( array( 'provider', 'key', 'secret' ) as $key ) {
			self::assertNotSame( '', (string) $fields[ $key ]['hint'], $key . ' needs a hint (03 §10.2.3).' );
		}
	}

	public function test_resilience_selects_size_to_content(): void {
		$fields = (array) $this->cards()['resilience']['fields'];
		$seen   = 0;

		foreach ( $fields as $field ) {
			if ( 'select' === ( $field['type'] ?? '' ) ) {
				++$seen;
				self::assertSame( 'fit', $field['width'], $field['name'] . ' must size to content (03 §10.2.4).' );
			}
		}

		self::assertSame( 2, $seen, 'The resilience card owns two selects.' );
	}
}

/**
 * Permissive $wpdb double: payload builders only need shapes, not rows.
 */
class StorageCards_Wpdb {

	/** @var string */
	public $prefix = 'wp_';
	/** @var string */
	public $base_prefix = 'wp_';

	/**
	 * @param string $query Query.
	 * @param mixed  ...$args Arguments.
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		return (string) $query;
	}

	/**
	 * @param string $query Query.
	 * @param string $output Output.
	 * @return array<int,mixed>
	 */
	public function get_results( $query = '', $output = 'OBJECT' ) {
		return array();
	}

	/**
	 * @param string $query Query.
	 * @return mixed
	 */
	public function get_row( $query = '' ) {
		return null;
	}

	/**
	 * @param string $query Query.
	 * @return mixed
	 */
	public function get_var( $query = '' ) {
		return null;
	}

	/**
	 * @param string $query Query.
	 * @return array<int,mixed>
	 */
	public function get_col( $query = '' ) {
		return array();
	}

	/**
	 * @param string $query Query.
	 * @return int
	 */
	public function query( $query ) {
		return 0;
	}

	/**
	 * @return string
	 */
	public function get_charset_collate() {
		return '';
	}

	/**
	 * @param string $text Text.
	 * @return string
	 */
	public function esc_like( $text ) {
		return (string) $text;
	}

	/**
	 * @param string $name Property.
	 * @return string
	 */
	public function __get( $name ) {
		return 'wp_' . $name;
	}
}
