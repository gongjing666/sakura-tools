<?php
/**
 * The dice-board editor contract: defaults, effect metadata and parameter shapes.
 *
 * The React editor renders whatever these arrays say. A missing badge, tone or
 * parameter control is not a cosmetic detail: it is a blank inspector field.
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Board_Service;

/**
 * Locks the visual-editor payload contract.
 */
final class LotteryBoardEditorTest extends TestCase {

	/**
	 * The canonical defaults the editor and the front-end board share.
	 *
	 * @return void
	 */
	public function test_default_rules_match_the_editor_contract(): void {
		$rules = Board_Service::default_rules();

		self::assertSame( 0, $rules['max_laps'] );
		self::assertSame( 'z', $rules['appearance']['arrangement'] );
		self::assertSame( 'neutral', $rules['appearance']['theme'] );
		self::assertSame( '#c7335b', $rules['appearance']['accent'] );
		self::assertSame( 'medium', $rules['appearance']['radius'] );
		self::assertSame( 'subtle', $rules['animation']['style'] );
		self::assertSame( 300, $rules['animation']['duration'] );
	}

	/**
	 * Every effect carries the metadata the canvas and inspector read.
	 *
	 * @return void
	 */
	public function test_effects_expose_visual_metadata(): void {
		$effects = Board_Service::effects();

		self::assertSame(
			array( 'start', 'empty', 'reward_points', 'reward_balance', 'move', 'teleport' ),
			array_column( $effects, 'type' )
		);

		foreach ( $effects as $effect ) {
			self::assertNotSame( '', (string) $effect['label'], $effect['type'] . ': label' );
			self::assertNotSame( '', (string) $effect['badge'], $effect['type'] . ': badge' );
			self::assertContains( $effect['tone'], array( 'start', 'empty', 'reward', 'action' ), $effect['type'] . ': tone' );
			self::assertArrayHasKey( 'kind', $effect['preview'], $effect['type'] . ': preview' );
		}

		self::assertNull( $effects[0]['param'] );
		self::assertNull( $effects[1]['param'] );
	}

	/**
	 * Parameter controls are explicit so the editor never guesses a field type.
	 *
	 * @return void
	 */
	public function test_parameter_metadata_is_usable_by_the_inspector(): void {
		$by_type = array_column( Board_Service::effects(), null, 'type' );

		self::assertSame( 'value', $by_type['reward_points']['param']['key'] );
		self::assertSame( 'number', $by_type['reward_points']['param']['control'] );
		self::assertSame( 1, $by_type['reward_points']['param']['min'] );

		self::assertSame( 'value', $by_type['reward_balance']['param']['key'] );
		self::assertSame( 0.01, $by_type['reward_balance']['param']['step'] );

		self::assertSame( 'delta', $by_type['move']['param']['key'] );
		self::assertSame( 'signed', $by_type['move']['preview']['kind'] );

		self::assertSame( 'target', $by_type['teleport']['param']['key'] );
		self::assertSame( 'tile', $by_type['teleport']['param']['control'] );
	}
}
