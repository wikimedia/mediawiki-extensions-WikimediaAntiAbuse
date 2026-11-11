<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers;

use MediaWiki\Block\Block;
use MediaWiki\Extension\GlobalBlocking\GlobalBlock;
use MediaWiki\Extension\GlobalBlocking\Hooks\GlobalBlockingGlobalBlockAuditHook;
use MediaWiki\Extension\WikimediaAntiAbuse\Jobs\CloseBlockedAccountCaseJob;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\CrossWikiJobPusher;
use MediaWiki\JobQueue\JobQueueGroup;
use Psr\Log\LoggerInterface;

/**
 * Queues closing an account's Flagged accounts cases on its wikis when it gets an indefinite global block.
 */
class AccountCaseGlobalBlockHandler implements GlobalBlockingGlobalBlockAuditHook {

	public function __construct(
		private readonly JobQueueGroup $jobQueueGroup,
		private readonly CrossWikiJobPusher $crossWikiJobPusher,
		private readonly LoggerInterface $logger,
	) {
	}

	/** @inheritDoc */
	public function onGlobalBlockingGlobalBlockAudit( GlobalBlock $globalBlock ): void {
		$blockedUser = $globalBlock->getTargetUserIdentity();
		if ( !$blockedUser || $globalBlock->getType() !== Block::TYPE_USER || !$globalBlock->isIndefinite() ) {
			return;
		}

		if ( $blockedUser->isRegistered() ) {
			$this->queueDelayedClose( $blockedUser->getId() );
		}

		$userName = $blockedUser->getName();
		$this->crossWikiJobPusher->pushToOtherAttachedWikis(
			$userName,
			CloseBlockedAccountCaseJob::newSpecForUserName( $userName )
		);
	}

	private function queueDelayedClose( int $userId ): void {
		$delayedJobsEnabled = $this->jobQueueGroup->get( CloseBlockedAccountCaseJob::TYPE )->delayedJobsEnabled();
		if ( !$delayedJobsEnabled ) {
			$this->logger->warning(
				'Queueing the close of the Flagged accounts case of user {userId} without a delay: ' .
				'the job queue does not support delayed jobs',
				[ 'userId' => $userId ]
			);
		}

		$this->jobQueueGroup->lazyPush( CloseBlockedAccountCaseJob::newSpec( $userId, $delayedJobsEnabled ) );
	}
}
