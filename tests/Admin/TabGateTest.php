<?php
/**
 * Tab gate contract tests.
 *
 * The gate is two-dimensional: environment (theme available) and user capability.
 * These tests only pin the parts that must never regress for the legacy tabs.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Covers Registry::tab_gate() / tab_meta().
 */
final class TabGateTest extends TestCase {

	/**
	 * Skips when the WordPress runtime (or the plugin autoloader) is missing.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if ( ! function_exists( '__' ) || ! function_exists( 'apply_filters' ) ) {
			$this->markTestSkipped( 'WordPress runtime is not available.' );
		}

		if ( ! class_exists( 'Sakura\\ImageOptimizer\\Admin\\Registry' ) ) {
			$this->markTestSkipped( 'Registry class is not autoloadable.' );
		}
	}

	/**
	 * A legacy tab without a gate must stay enabled with an empty note / code.
	 *
	 * @return void
	 */
	public function test_legacy_tab_without_gate_is_enabled(): void {
		$gate = \Sakura\ImageOptimizer\Admin\Registry::tab_gate( 'files', 'settings' );

		$this->assertTrue( $gate['enabled'] );
		$this->assertSame( '', $gate['note'] );
		$this->assertSame( '', $gate['code'] );
		$this->assertSame( 'review', $gate['caps'] );
		$this->assertArrayHasKey( 'capable', $gate );
	}

	/**
	 * An unknown tab must fall through the fast path instead of throwing.
	 *
	 * @return void
	 */
	public function test_unknown_tab_uses_fast_path(): void {
		$gate = \Sakura\ImageOptimizer\Admin\Registry::tab_gate( 'files', 'does-not-exist' );

		$this->assertTrue( $gate['enabled'] );
		$this->assertSame( '', $gate['note'] );
		$this->assertSame( '', $gate['code'] );
	}

	/**
	 * The zibll tab must expose the documented five-key gate contract.
	 *
	 * @return void
	 */
	public function test_zibll_tab_exposes_gate_contract(): void {
		$gate = \Sakura\ImageOptimizer\Admin\Registry::tab_gate( 'files', 'zibll' );

		$this->assertCount( 5, $gate );
		$this->assertArrayHasKey( 'enabled', $gate );
		$this->assertArrayHasKey( 'note', $gate );
		$this->assertArrayHasKey( 'code', $gate );
		$this->assertArrayHasKey( 'caps', $gate );
		$this->assertArrayHasKey( 'capable', $gate );

		$this->assertSame( 'zibll', $gate['code'] );
		$this->assertSame( 'manage', $gate['caps'] );
	}

	/**
	 * Outside a Zibll site the tab must be closed and explain why.
	 *
	 * The assertion is conditional so the test stays valid on a Zibll checkout.
	 *
	 * @return void
	 */
	public function test_zibll_tab_is_closed_outside_zibll(): void {
		if ( ! class_exists( 'Nboke\\UserFiles\\Services\\Zibll_Bridge' ) ) {
			$this->markTestSkipped( 'Zibll_Bridge is not autoloadable.' );
		}

		if ( \Nboke\UserFiles\Services\Zibll_Bridge::instance()->is_zibll_theme() ) {
			$this->markTestSkipped( 'Active theme is Zibll; the closed branch cannot be exercised here.' );
		}

		$gate = \Sakura\ImageOptimizer\Admin\Registry::tab_gate( 'files', 'zibll' );

		$this->assertFalse( $gate['enabled'] );
		$this->assertNotSame( '', $gate['note'] );
	}

	/**
	 * tab_meta() returns the raw definition, including the label.
	 *
	 * @return void
	 */
	public function test_review_only_user_can_open_queue_but_not_the_audit_log(): void {
		$GLOBALS['sakura_test_can'] = array(
			'manage_options'                => false,
			'sufm_admin_review_deletions'   => true,
			'sufm_admin_delete_files'       => false,
			'sufm_view_audit'               => false,
		);

		$queue = \Sakura\ImageOptimizer\Admin\Registry::tab_gate( 'files', 'queue' );
		$log   = \Sakura\ImageOptimizer\Admin\Registry::tab_gate( 'files', 'log' );

		$this->assertSame( 'review', $queue['caps'] );
		$this->assertTrue( $queue['capable'] );
		$this->assertSame( 'audit', $log['caps'] );
		$this->assertFalse( $log['capable'] );
	}

	public function test_audit_capability_opens_the_log_tab_without_delete(): void {
		$GLOBALS['sakura_test_can'] = array(
			'manage_options'              => false,
			'sufm_admin_review_deletions' => true,
			'sufm_admin_delete_files'     => false,
			'sufm_view_audit'             => true,
		);

		$log = \Sakura\ImageOptimizer\Admin\Registry::tab_gate( 'files', 'log' );

		$this->assertSame( 'audit', $log['caps'] );
		$this->assertTrue( $log['capable'] );
	}

	public function test_direct_delete_alone_no_longer_opens_the_audit_tab(): void {
		$GLOBALS['sakura_test_can'] = array(
			'manage_options'          => false,
			'sufm_admin_delete_files' => true,
			'sufm_view_audit'         => false,
		);

		$log = \Sakura\ImageOptimizer\Admin\Registry::tab_gate( 'files', 'log' );

		$this->assertFalse( $log['capable'] );
	}

	public function test_tab_meta_returns_definition(): void {
		$meta = \Sakura\ImageOptimizer\Admin\Registry::tab_meta( 'files', 'zibll' );

		$this->assertArrayHasKey( 'label', $meta );
		$this->assertArrayHasKey( 'gate', $meta );
		$this->assertSame( array(), \Sakura\ImageOptimizer\Admin\Registry::tab_meta( 'files', 'nope' ) );
	}

	/**
	 * The module gate closes the tab and owns the explanation.
	 *
	 * @return void
	 */
	public function test_module_gate_closes_tab_and_wins_the_explanation(): void {
		$tab_checks = 0;
		$state      = $this->resolve_gate(
			array(
				'when' => static fn(): bool => false,
				'note' => static fn(): string => 'module closed',
				'code' => 'module',
			),
			array(
				'when' => static function () use ( &$tab_checks ): bool {
					++$tab_checks;
					return true;
				},
				'note' => static fn(): string => 'tab closed',
				'code' => 'tab',
			)
		);

		$this->assertFalse( $state['enabled'] );
		$this->assertSame( 'module closed', $state['note'] );
		$this->assertSame( 'module', $state['code'] );
		$this->assertSame( 0, $tab_checks, 'A closed module must short-circuit the tab gate.' );
	}

	/**
	 * Tab gates still stack on an open module gate.
	 *
	 * @return void
	 */
	public function test_tab_gate_stacks_on_open_module_gate(): void {
		$state = $this->resolve_gate(
			array( 'when' => static fn(): bool => true ),
			array(
				'when' => static fn(): bool => false,
				'note' => static fn(): string => 'tab closed',
				'code' => 'tab',
			)
		);

		$this->assertFalse( $state['enabled'] );
		$this->assertSame( 'tab closed', $state['note'] );
		$this->assertSame( 'tab', $state['code'] );
	}

	/**
	 * Both layers open: no note, no code.
	 *
	 * @return void
	 */
	public function test_open_layers_return_empty_note_and_code(): void {
		$state = $this->resolve_gate(
			array( 'when' => static fn(): bool => true ),
			array( 'when' => static fn(): bool => true )
		);

		$this->assertTrue( $state['enabled'] );
		$this->assertSame( '', $state['note'] );
		$this->assertSame( '', $state['code'] );
	}

	/**
	 * A caps-only tab gate has no `when` and must not close the tab.
	 *
	 * @return void
	 */
	public function test_caps_only_tab_gate_passes(): void {
		$state = $this->resolve_gate( array(), array( 'caps' => 'review' ) );

		$this->assertTrue( $state['enabled'] );
		$this->assertSame( '', $state['code'] );
	}

	/**
	 * A failing module gate without a note still closes with its code.
	 *
	 * @return void
	 */
	public function test_module_gate_without_note_keeps_code(): void {
		$state = $this->resolve_gate( array( 'when' => static fn(): bool => false, 'code' => 'm' ), array() );

		$this->assertFalse( $state['enabled'] );
		$this->assertSame( '', $state['note'] );
		$this->assertSame( 'm', $state['code'] );
	}

	/**
	 * A throwing module gate fails closed instead of breaking the request.
	 *
	 * @return void
	 */
	public function test_module_gate_exception_fails_closed(): void {
		$state = $this->resolve_gate(
			array(
				'when' => static function (): bool {
					throw new \RuntimeException( 'boom' );
				},
				'code' => 'zibll',
			),
			array()
		);

		$this->assertFalse( $state['enabled'] );
		$this->assertSame( 'zibll', $state['code'] );
	}

	/**
	 * The zibll gate moved to the module: performance carries no gate of its own.
	 *
	 * @return void
	 */
	public function test_zibll_module_owns_the_gate(): void {
		$modules = \Sakura\ImageOptimizer\Admin\Registry::modules();

		$this->assertArrayHasKey( 'gate', $modules['zibll'] );
		$this->assertArrayNotHasKey( 'gate', $modules['zibll']['tabs']['performance'] );

		$gate = \Sakura\ImageOptimizer\Admin\Registry::tab_gate( 'zibll', 'performance' );

		$this->assertCount( 5, $gate );
		$this->assertSame( 'zibll', $gate['code'] );
		$this->assertSame( 'manage', $gate['caps'] );
	}

	/**
	 * Invokes the private gate resolver so the merge rules can be tested directly.
	 *
	 * @param array<string,mixed> $module_gate Module level gate.
	 * @param array<string,mixed> $tab_gate    Tab level gate.
	 * @return array{enabled:bool,note:string,code:string}
	 */
	private function resolve_gate( array $module_gate, array $tab_gate ): array {
		$method = new \ReflectionMethod( \Sakura\ImageOptimizer\Admin\Registry::class, 'resolve_gate' );
		$method->setAccessible( true );

		/** @var array{enabled:bool,note:string,code:string} $state */
		$state = $method->invoke( null, $module_gate, $tab_gate );

		return $state;
	}
}
