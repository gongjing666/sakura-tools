<?php
/**
 * Regression for the sender label Zibll prints under a notification title.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Tests;

require_once __DIR__ . '/fixtures/zib-msg.php';
require_once dirname( __DIR__ ) . '/src/UserFiles/Services/Notifier.php';

use Nboke\UserFiles\Services\Notifier;
use PHPUnit\Framework\TestCase;

/**
 * A message written from cron has no current user; without an explicit sender
 * Zibll prints the raw "0" where the sender name belongs.
 */
final class NotifierSenderTest extends TestCase {

	/**
	 * The theme message carries the system identity, not an empty sender.
	 *
	 * @return void
	 */
	public function test_theme_message_uses_the_system_sender(): void {
		$notifier = ( new \ReflectionClass( Notifier::class ) )->newInstanceWithoutConstructor();
		$method   = new \ReflectionMethod( Notifier::class, 'theme_message' );

		$method->setAccessible( true );

		$id = $method->invoke(
			$notifier,
			7,
			'completed',
			array(
				'count' => 1,
			)
		);

		$this->assertSame( 4242, $id );
		$this->assertSame( 'admin', \ZibMsg::$captured['send_user'] );
		$this->assertSame( 'system', \ZibMsg::$captured['type'] );
		$this->assertSame( '删除已完成', \ZibMsg::$captured['title'] );
		$this->assertSame( '您申请删除的内容已执行完成。', \ZibMsg::$captured['content'] );
	}
}
