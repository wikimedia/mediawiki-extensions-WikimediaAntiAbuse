<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers;

use MediaWiki\Extension\CentralAuth\Hooks\CentralAuthGlobalUserLockStatusChangedHook;
use MediaWiki\Extension\CentralAuth\User\CentralAuthUser;
use MediaWiki\Extension\WikimediaAntiAbuse\Jobs\CloseBlockedAccountCaseJob;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\CrossWikiJobPusher;
use MediaWiki\JobQueue\JobQueueGroup;

/**
 * Queues closing an account's Flagged accounts cases on its attached wikis when the global account is locked.
 */
class AccountCaseGlobalLockHandler implements CentralAuthGlobalUserLockStatusChangedHook {

	public function __construct(
		private readonly JobQueueGroup $jobQueueGroup,
		private readonly CrossWikiJobPusher $crossWikiJobPusher,
	) {
	}

	/** @inheritDoc */
	public function onCentralAuthGlobalUserLockStatusChanged( CentralAuthUser $centralAuthUser, bool $isLocked ): void {
		if ( !$isLocked ) {
			return;
		}

		$userName = $centralAuthUser->getName();
		$jobSpec = CloseBlockedAccountCaseJob::newSpecForUserName( $userName );
		if ( $centralAuthUser->isAttached() ) {
			$this->jobQueueGroup->lazyPush( $jobSpec );
		}
		$this->crossWikiJobPusher->pushToOtherAttachedWikis( $userName, $jobSpec );
	}
}
