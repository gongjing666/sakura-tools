<?php
/**
 * The admin page contract, enforced per route.
 *
 * Rules: docs/开发规则/14-后台页面契约.md.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Admin\App_Manifest;
use Sakura\ImageOptimizer\Admin\Layout;
use Sakura\ImageOptimizer\Admin\Payload_Contract;

/**
 * Every allowlisted route must return the six-key payload.
 *
 * The current manifest contains all 18 routes. Each route is checked for the
 * full payload contract, ordered cards, layout registration, and REST refresh.
 */
final class PageContractTest extends TestCase {

	/**
	 * Pages this round migrates; they must satisfy the whole contract.
	 *
	 * @var array<int,string>
	 */
	private const STRICT = array(
		'system-settings',
		'image-rules',
		'image-thumb',
		'image-backup',
		'image-stats',
		'storage-connection',
		'storage-sync',
		'storage-queue',
		'storage-rewrite',
		'storage-cost',
		'files-settings',
		'files-queue',
		'files-log',
		'zibll-performance',
		'lottery-environment',
		'lottery-rules',
		'lottery-pools',
		'lottery-board',
		'lottery-fulfillment',
		'lottery-records',
		'lottery-audit',
		'lottery-economics',
		'files-zibll',
	);

	/**
	 * Previous wpdb double.
	 *
	 * @var mixed
	 */
	private $previous_wpdb;

	/**
	 * Install the permissive database double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['sakura_test_options'] = array();
		$GLOBALS['sakura_test_can']     = true;
		$_GET                           = array();

		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']     = new PageContract_Wpdb();
	}

	/**
	 * Restore the database double.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$GLOBALS['wpdb']                = $this->previous_wpdb;
		$GLOBALS['sakura_test_options'] = array();
		$GLOBALS['sakura_test_can']     = true;
		$_GET                           = array();

		parent::tearDown();
	}

	/**
	 * Every route on the allowlist is inspected; all eighteen pages pass.
	 *
	 * @return void
	 */
	public function test_every_route_meets_the_page_contract(): void {
		$routes = App_Manifest::routes();

		self::assertCount( 23, $routes );

		foreach ( array_keys( $routes ) as $page ) {
			try {
				$raw = App_Manifest::raw_payload( (string) $page );
			} catch ( \Throwable $error ) {
				if ( in_array( $page, self::STRICT, true ) ) {
					self::fail( $page . ': builder threw ' . $error->getMessage() );
				}
				continue;
			}

			self::assertIsArray( $raw, $page . ': no payload' );

			self::assertSame( array(), Payload_Contract::missing( $raw ), $page . ': missing ' . implode( ',', Payload_Contract::missing( $raw ) ) );

			$cards = Payload_Contract::cards( $raw['cards'] ?? array() );
			self::assertNotEmpty( $cards, $page . ': cards must be a non-empty list' );

			foreach ( $cards as $card ) {
				self::assertArrayHasKey( 'id', $card, $page . ': every card needs an id' );
			}

			$layout = Layout::layout_for_page( (string) $page );
			self::assertArrayHasKey( $layout, Layout::PAGES, $page . ': layout not registered' );
			self::assertSame(
				array_values( Layout::PAGES[ $layout ]['order'] ),
				array_map( static fn( array $card ): string => (string) $card['id'], $cards ),
				$page . ': cards must follow Layout order'
			);

			self::assertSame( array(), Payload_Contract::stray_keys( $raw ), $page . ': stray top-level ' . implode( ',', Payload_Contract::stray_keys( $raw ) ) );
			self::assertIsArray( $raw['strings'], $page . ': strings' );
			self::assertNotEmpty( $raw['strings'], $page . ': strings must carry the copy' );
			self::assertNotSame( '', (string) ( $raw['rest']['url'] ?? '' ), $page . ': rest.url' );
			self::assertNotSame( '', (string) ( $raw['rest']['nonce'] ?? '' ), $page . ': rest.nonce' );

			$active_tabs = array_values(
				array_filter(
					(array) ( $raw['chrome']['tabs'] ?? array() ),
					static fn( array $tab ): bool => ! empty( $tab['active'] )
				)
			);
			self::assertCount( 1, $active_tabs, $page . ': exactly one tab must be active' );
			self::assertSame(
				(string) $routes[ $page ]['tab'],
				(string) $active_tabs[0]['id'],
				$page . ': the active tab must be the route tab'
			);

			$normalised = Payload_Contract::normalize( $raw, (string) $page );
			self::assertNotSame( '', (string) $normalised['rest']['refresh'], $page . ': rest.refresh' );
		}
	}

	/**
	 * The review tab keeps the legacy `files-queue` page id.
	 *
	 * Its page id suffix is "queue", not the tab id, so deriving the tab from
	 * the id string left the tab strip with no active item on 用户与审核.
	 *
	 * @return void
	 */
	public function test_files_queue_reports_the_review_tab(): void {
		$raw = App_Manifest::raw_payload( 'files-queue' );

		self::assertSame( 'review', $raw['page']['tab'] ?? '' );
	}

	/**
	 * The normaliser adds refresh and turns a card map into an ordered list.
	 *
	 * @return void
	 */
	public function test_normalise_fills_refresh_and_orders_cards(): void {
		$payload = Payload_Contract::normalize(
			array(
				'page'    => array( 'id' => 'x' ),
				'head'    => array(),
				'chrome'  => array(),
				'cards'   => array( 'runtime' => array( 'title' => 'A' ), 'engine' => array( 'title' => 'B' ) ),
				'strings' => array( 'x' => 'y' ),
				'rest'    => array( 'url' => 'https://example.test/rest', 'nonce' => 'n' ),
			),
			'x'
		);

		self::assertSame( array( 'runtime', 'engine' ), array_column( $payload['cards'], 'id' ) );
		self::assertStringContainsString( '/pages/x', (string) $payload['rest']['refresh'] );
	}
}

/**
 * Permissive $wpdb double: payload builders only need shapes, not rows.
 */
class PageContract_Wpdb {

	/** @var string */
	public $prefix = 'wp_';
	/** @var string */
	public $base_prefix = 'wp_';
	/** @var string */
	public $posts = 'wp_posts';
	/** @var string */
	public $postmeta = 'wp_postmeta';
	/** @var string */
	public $options = 'wp_options';
	/** @var string */
	public $users = 'wp_users';
	/** @var string */
	public $usermeta = 'wp_usermeta';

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
	 * @param string $table Table.
	 * @param array  $data  Data.
	 * @return int
	 */
	public function insert( $table, $data ) {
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
