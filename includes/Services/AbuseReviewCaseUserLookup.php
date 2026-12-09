<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Services;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewShownCases;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\FlaggedAccountCaseProperties;
use MediaWiki\Permissions\Authority;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityLookup;

/**
 * Decides who can view the flagged edits queue, and which cases and flag counts each viewer sees.
 */
class AbuseReviewCaseUserLookup {

	public const int MAX_CASE_READS = 10;

	public function __construct(
		private readonly bool $isQueueEnabled,
		private readonly UserIdentityLookup $userIdentityLookup,
		private readonly ActorNormalization $actorNormalization,
		private readonly AbuseReviewAccountBlockLookup $accountBlockLookup,
		private readonly AbuseReviewAccountCaseLookup $caseLookup,
		private readonly AbuseReviewEnabledTagsProvider $enabledTagsProvider,
	) {
	}

	/**
	 * Returns whether the queue is enabled, the viewer has its view rights and can see at least one enabled flag.
	 */
	public function canViewQueue( Authority $viewer ): bool {
		if ( !$this->isQueueEnabled ) {
			return false;
		}

		if ( !$viewer->isAllowedAll( ...AbuseReviewAccountQueue::FLAGGED_EDITS->getViewRights() ) ) {
			return false;
		}

		return $this->enabledTagsProvider->getViewableReviewableTags( $viewer ) !== [];
	}

	/**
	 * Returns the cases whose accounts are not blocked, locked or suppressed, with the flag counts the viewer can see.
	 *
	 * @param AbuseReviewCase[] $cases
	 */
	public function getShownCases( array $cases, Authority $viewer ): AbuseReviewShownCases {
		$usersByActorId = $this->getUnblockedUsers( $cases );
		$shownCases = [];
		foreach ( $cases as $case ) {
			if ( isset( $usersByActorId[$case->actorId] ) ) {
				$shownCases[] = $case;
			}
		}

		return new AbuseReviewShownCases(
			$shownCases,
			$usersByActorId,
			$this->getViewableFlagCounts( $shownCases, $viewer )
		);
	}

	/**
	 * Returns whether the viewer sees the case in the Flagged accounts tab: its account is not blocked, locked or
	 * suppressed, and, in the flagged edits queue, it has enough flags that the viewer can see.
	 */
	public function isCaseShown( AbuseReviewCase $case, Authority $viewer ): bool {
		$shownCases = $this->getShownCases( [ $case ], $viewer );
		if ( !$shownCases->cases ) {
			return false;
		}

		if ( $case->queue === AbuseReviewAccountQueue::FLAGGED_EDITS ) {
			$flagCount = array_sum( $shownCases->flagCountsByCaseId[$case->id] );

			return $flagCount >= FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD;
		}

		return true;
	}

	/**
	 * @param AbuseReviewCase[] $cases
	 * @return array<int,array<string,int>>
	 */
	private function getViewableFlagCounts( array $cases, Authority $viewer ): array {
		$caseIds = [];
		foreach ( $cases as $case ) {
			$caseIds[] = $case->id;
		}
		$propertiesByCaseId = $this->caseLookup->getPropertiesOfCases( $caseIds );
		$viewableFlags = $this->enabledTagsProvider->getViewableReviewableTags( $viewer );

		$flagCountsByCaseId = [];
		foreach ( $cases as $case ) {
			$flagCountsByCaseId[$case->id] = $this->getViewableCounts(
				$propertiesByCaseId[$case->id] ?? [],
				$viewableFlags
			);
		}

		return $flagCountsByCaseId;
	}

	/**
	 * @param array<string,int> $properties
	 * @param string[] $viewableFlags
	 * @return array<string,int>
	 */
	private function getViewableCounts( array $properties, array $viewableFlags ): array {
		$flagCounts = [];
		foreach ( $viewableFlags as $flag ) {
			$count = $properties[FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . $flag] ?? 0;
			if ( $count > 0 ) {
				$flagCounts[$flag] = $count;
			}
		}

		return $flagCounts;
	}

	/**
	 * Similar to CompositeBlockChecker::getUserIdsNotBlocked() in CheckUser.
	 *
	 * @param AbuseReviewCase[] $cases
	 * @return array<int,UserIdentity>
	 */
	private function getUnblockedUsers( array $cases ): array {
		$usersByActorId = $this->getUsersByActorId( $cases );
		$blockedUserIds = $this->accountBlockLookup->getBlockedUserIds( $usersByActorId );
		$blockedUserIdSet = array_flip( $blockedUserIds );
		$unblockedUsersByActorId = [];
		foreach ( $usersByActorId as $actorId => $user ) {
			if ( !isset( $blockedUserIdSet[$user->getId()] ) ) {
				$unblockedUsersByActorId[$actorId] = $user;
			}
		}

		return $unblockedUsersByActorId;
	}

	/**
	 * @param AbuseReviewCase[] $cases
	 * @return array<int,UserIdentity>
	 */
	private function getUsersByActorId( array $cases ): array {
		if ( !$cases ) {
			return [];
		}

		$actorIds = [];
		foreach ( $cases as $case ) {
			$actorIds[] = $case->actorId;
		}
		$actorRows = $this->userIdentityLookup->newSelectQueryBuilder()
			->select( [ 'actor_id', 'actor_name', 'actor_user' ] )
			->where( [ 'actor_id' => $actorIds ] )
			->caller( __METHOD__ )
			->fetchResultSet();

		$usersByActorId = [];
		foreach ( $actorRows as $row ) {
			$usersByActorId[(int)$row->actor_id] = $this->actorNormalization->newActorFromRow( $row );
		}

		return $usersByActorId;
	}
}
