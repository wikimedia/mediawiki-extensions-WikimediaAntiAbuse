<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Jobs;

use MediaWiki\Config\Config;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseState;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountBlockLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseManager;
use MediaWiki\JobQueue\IJobSpecification;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityLookup;
use Psr\Log\LoggerInterface;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Closes an account's open Flagged accounts case if it still has an indefinite sitewide block, a lock or a suppression.
 */
class CloseBlockedAccountCaseJob extends Job {

	public const string TYPE = 'wikimediaAntiAbuseCloseBlockedAccountCase';

	/** Delay the job to give time for a user to manually close the abuse review case */
	private const int DELAY_SECONDS = 3600;

	public function __construct(
		array $params,
		private readonly Config $config,
		private readonly UserIdentityLookup $userIdentityLookup,
		private readonly AbuseReviewAccountCaseLookup $caseLookup,
		private readonly AbuseReviewAccountCaseManager $caseManager,
		private readonly AbuseReviewAccountBlockLookup $blockLookup,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct( self::TYPE, $params );
	}

	public static function newSpec( int $userId, bool $delayedJobsEnabled ): IJobSpecification {
		// The account can be renamed before the job runs.
		$params = [ 'userId' => $userId ];
		if ( $delayedJobsEnabled ) {
			$params['jobReleaseTimestamp'] = ConvertibleTimestamp::time() + self::DELAY_SECONDS;
		}

		return new JobSpecification( self::TYPE, $params );
	}

	/** Returns a job spec with no delay, for a different wiki where the local user ID is not known */
	public static function newSpecForUserName( string $userName ): IJobSpecification {
		return new JobSpecification( self::TYPE, [ 'userName' => $userName ] );
	}

	/** @inheritDoc */
	public function run(): bool {
		if ( !$this->config->get( 'WikimediaAntiAbuseEnableFlaggedAccountsQueue' ) ) {
			$this->logger->debug( 'Not closing a Flagged accounts case: the queue is disabled', $this->params );

			return true;
		}

		$user = $this->getUser();
		if ( !$user ) {
			return true;
		}

		$case = $this->getOpenCase( $user );
		if ( !$case ) {
			return true;
		}

		if ( !$this->blockLookup->isIndefinitelyBlocked( $user ) ) {
			$this->logger->info(
				'Not closing the Flagged accounts case of user {userId}: no indefinite block, lock or suppression',
				[ 'userId' => $user->getId(), 'caseId' => $case->id ]
			);

			return true;
		}

		$this->caseManager->closeCase( $case );

		return true;
	}

	private function getUser(): ?UserIdentity {
		if ( isset( $this->params['userName'] ) ) {
			$user = $this->userIdentityLookup->getUserIdentityByName( $this->params['userName'] );
			if ( !$user ) {
				$this->logger->warning(
					'Not closing the Flagged accounts case of user {userName}: the user does not exist',
					[ 'userName' => $this->params['userName'] ]
				);
			}

			return $user;
		}

		$userId = (int)$this->params['userId'];
		$user = $this->userIdentityLookup->getUserIdentityByUserId( $userId );
		if ( !$user ) {
			$this->logger->warning(
				'Not closing the Flagged accounts case of user {userId}: the user does not exist',
				[ 'userId' => $userId ]
			);
		}

		return $user;
	}

	private function getOpenCase( UserIdentity $user ): ?AbuseReviewCase {
		$case = $this->caseLookup->getCase( $user, AbuseReviewAccountQueue::FLAGGED_ACCOUNTS );
		if ( $case?->state !== AbuseReviewCaseState::OPEN ) {
			$this->logger->debug(
				'Not closing the Flagged accounts case of user {userId}: no open case',
				[ 'userId' => $user->getId() ]
			);

			return null;
		}

		return $case;
	}
}
