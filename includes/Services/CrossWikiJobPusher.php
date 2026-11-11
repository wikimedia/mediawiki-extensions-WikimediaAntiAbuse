<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Services;

use LogicException;
use MediaWiki\Extension\CentralAuth\User\CentralAuthUser;
use MediaWiki\JobQueue\Exceptions\JobQueueError;
use MediaWiki\JobQueue\IJobSpecification;
use MediaWiki\JobQueue\JobQueueGroupFactory;
use Psr\Log\LoggerInterface;

/**
 * Pushes jobs to the other wikis where a global account is attached.
 */
class CrossWikiJobPusher {

	public function __construct(
		private readonly JobQueueGroupFactory $jobQueueGroupFactory,
		private readonly LoggerInterface $logger,
		private readonly bool $isCentralAuthLoaded,
		private readonly string $currentWikiId,
	) {
	}

	/**
	 * Creates a job with the specified {@link IJobSpecification} on each other wiki where the user has a local account
	 */
	public function pushToOtherAttachedWikis( string $userName, IJobSpecification $jobSpec ): void {
		if ( !$this->isCentralAuthLoaded ) {
			return;
		}

		$attachedWikiIds = CentralAuthUser::getInstanceByName( $userName )->listAttached();
		foreach ( $attachedWikiIds as $wikiId ) {
			if ( $wikiId === $this->currentWikiId ) {
				continue;
			}

			try {
				$this->jobQueueGroupFactory->makeJobQueueGroup( $wikiId )->lazyPush( $jobSpec );
			} catch ( LogicException | JobQueueError $exception ) {
				// An unknown wiki throws a LogicException, and a CLI push can throw a JobQueueError.
				$this->logger->warning(
					'Failed to push the {jobType} job to the wiki {wikiId}: {error}',
					[
						'jobType' => $jobSpec->getType(),
						'wikiId' => $wikiId,
						'error' => $exception->getMessage(),
						'exception' => $exception,
					]
				);
			}
		}
	}
}
