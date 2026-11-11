<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Unit\Hooks\Handlers;

use MediaWiki\Block\Block;
use MediaWiki\Extension\GlobalBlocking\GlobalBlock;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\AccountCaseGlobalBlockHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Jobs\CloseBlockedAccountCaseJob;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\CrossWikiJobPusher;
use MediaWiki\JobQueue\JobQueue;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\AccountCaseGlobalBlockHandler
 */
class AccountCaseGlobalBlockHandlerTest extends MediaWikiUnitTestCase {

	private const string USER_NAME = 'Blocked user';

	private JobQueueGroup&MockObject $jobQueueGroup;
	private CrossWikiJobPusher&MockObject $crossWikiJobPusher;
	private AccountCaseGlobalBlockHandler $handler;

	protected function setUp(): void {
		parent::setUp();

		if ( !class_exists( GlobalBlock::class ) ) {
			$this->markTestSkipped( 'GlobalBlocking is not loaded' );
		}

		$this->jobQueueGroup = $this->createMock( JobQueueGroup::class );
		$this->crossWikiJobPusher = $this->createMock( CrossWikiJobPusher::class );
		$this->handler = new AccountCaseGlobalBlockHandler(
			$this->jobQueueGroup,
			$this->crossWikiJobPusher,
			new NullLogger()
		);
	}

	/** @dataProvider provideNoJob */
	public function testDoesNotQueueJob( UserIdentity $target, int $type, bool $isIndefinite ): void {
		$this->jobQueueGroup->expects( $this->never() )
			->method( 'lazyPush' );
		$this->crossWikiJobPusher->expects( $this->never() )
			->method( 'pushToOtherAttachedWikis' );

		$this->handler->onGlobalBlockingGlobalBlockAudit( $this->newGlobalBlock( $target, $type, $isIndefinite ) );
	}

	public static function provideNoJob(): array {
		$user = new UserIdentityValue( 42, self::USER_NAME );
		$ipAddress = new UserIdentityValue( 0, '1.2.3.4' );

		return [
			'Block of an IP address' => [
				'target' => $ipAddress,
				'type' => Block::TYPE_IP,
				'isIndefinite' => true,
			],
			'Temporary block of a user' => [
				'target' => $user,
				'type' => Block::TYPE_USER,
				'isIndefinite' => false,
			],
		];
	}

	/** @dataProvider provideBlockedUser */
	public function testQueuesJob( int $userId, int $localPushCount ): void {
		$this->jobQueueGroup->expects( $this->exactly( $localPushCount ) )
			->method( 'get' )
			->with( CloseBlockedAccountCaseJob::TYPE )
			->willReturn( $this->createMock( JobQueue::class ) );
		$this->jobQueueGroup->expects( $this->exactly( $localPushCount ) )
			->method( 'lazyPush' )
			->with( CloseBlockedAccountCaseJob::newSpec( $userId, false ) );
		$this->crossWikiJobPusher->expects( $this->once() )
			->method( 'pushToOtherAttachedWikis' )
			->with( self::USER_NAME, CloseBlockedAccountCaseJob::newSpecForUserName( self::USER_NAME ) );

		$this->handler->onGlobalBlockingGlobalBlockAudit(
			$this->newGlobalBlock( new UserIdentityValue( $userId, self::USER_NAME ), Block::TYPE_USER, true )
		);
	}

	public static function provideBlockedUser(): array {
		return [
			'User with an account on this wiki' => [ 'userId' => 42, 'localPushCount' => 1 ],
			'User without an account on this wiki' => [ 'userId' => 0, 'localPushCount' => 0 ],
		];
	}

	private function newGlobalBlock( UserIdentity $target, int $type, bool $isIndefinite ): GlobalBlock {
		return $this->createConfiguredMock(
			GlobalBlock::class,
			[ 'getTargetUserIdentity' => $target, 'getType' => $type, 'isIndefinite' => $isIndefinite ]
		);
	}
}
