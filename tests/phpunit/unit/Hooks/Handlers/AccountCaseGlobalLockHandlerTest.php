<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Unit\Hooks\Handlers;

use MediaWiki\Extension\CentralAuth\User\CentralAuthUser;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\AccountCaseGlobalLockHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Jobs\CloseBlockedAccountCaseJob;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\CrossWikiJobPusher;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWikiUnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\AccountCaseGlobalLockHandler
 */
class AccountCaseGlobalLockHandlerTest extends MediaWikiUnitTestCase {

	private const string USER_NAME = 'Locked user';

	private JobQueueGroup&MockObject $jobQueueGroup;
	private CrossWikiJobPusher&MockObject $crossWikiJobPusher;
	private AccountCaseGlobalLockHandler $handler;

	protected function setUp(): void {
		parent::setUp();

		if ( !class_exists( CentralAuthUser::class ) ) {
			$this->markTestSkipped( 'CentralAuth is not loaded' );
		}

		$this->jobQueueGroup = $this->createMock( JobQueueGroup::class );
		$this->crossWikiJobPusher = $this->createMock( CrossWikiJobPusher::class );
		$this->handler = new AccountCaseGlobalLockHandler( $this->jobQueueGroup, $this->crossWikiJobPusher );
	}

	public function testDoesNotQueueJobOnUnlock(): void {
		$centralAuthUser = $this->createNoOpMock( CentralAuthUser::class );
		$this->jobQueueGroup->expects( $this->never() )
			->method( 'lazyPush' );
		$this->crossWikiJobPusher->expects( $this->never() )
			->method( 'pushToOtherAttachedWikis' );

		$this->handler->onCentralAuthGlobalUserLockStatusChanged( $centralAuthUser, false );
	}

	/** @dataProvider provideLockedUser */
	public function testQueuesJobOnLock( bool $isAttached, int $localPushCount ): void {
		$centralAuthUser = $this->createMock( CentralAuthUser::class );
		$centralAuthUser->expects( $this->once() )
			->method( 'getName' )
			->willReturn( self::USER_NAME );
		$centralAuthUser->expects( $this->once() )
			->method( 'isAttached' )
			->willReturn( $isAttached );
		$this->jobQueueGroup->expects( $this->exactly( $localPushCount ) )
			->method( 'lazyPush' )
			->with( CloseBlockedAccountCaseJob::newSpecForUserName( self::USER_NAME ) );
		$this->crossWikiJobPusher->expects( $this->once() )
			->method( 'pushToOtherAttachedWikis' )
			->with( self::USER_NAME, CloseBlockedAccountCaseJob::newSpecForUserName( self::USER_NAME ) );

		$this->handler->onCentralAuthGlobalUserLockStatusChanged( $centralAuthUser, true );
	}

	public static function provideLockedUser(): array {
		return [
			'User attached on this wiki' => [ 'isAttached' => true, 'localPushCount' => 1 ],
			'User not attached on this wiki' => [ 'isAttached' => false, 'localPushCount' => 0 ],
		];
	}
}
