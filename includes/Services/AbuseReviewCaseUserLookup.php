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
 * Decides who can view each account queue of the Flagged accounts tab, and which cases and flag counts each viewer
 * sees.
 */
class AbuseReviewCaseUserLookup {

	public const int MAX_CASE_READS = 10;

	/**
	 * @param AbuseReviewAccountQueue[] $enabledQueues
	 * @param UserIdentityLookup $userIdentityLookup
	 * @param ActorNormalization $actorNormalization
	 * @param AbuseReviewAccountBlockLookup $accountBlockLookup
	 * @param AbuseReviewAccountCaseLookup $caseLookup
	 * @param AbuseReviewEnabledTagsProvider $enabledTagsProvider
	 */
	public function __construct(
		private readonly array $enabledQueues,
		private readonly UserIdentityLookup $userIdentityLookup,
		private readonly ActorNormalization $actorNormalization,
		private readonly AbuseReviewAccountBlockLookup $accountBlockLookup,
		private readonly AbuseReviewAccountCaseLookup $caseLookup,
		private readonly AbuseReviewEnabledTagsProvider $enabledTagsProvider,
	) {
	}

	/**
	 * Returns whether the viewer can see at least one account queue, and so can see the Flagged accounts tab.
	 */
	public function canViewQueue( Authority $viewer ): bool {
		return $this->getViewableQueues( $viewer ) !== [];
	}

	/**
	 * Returns the enabled account queues for which the viewer has the view rights. The flagged edits queue also needs
	 * an enabled flag that the viewer can see. A viewer with a sitewide block cannot view any queues.
	 *
	 * @return AbuseReviewAccountQueue[]
	 */
	public function getViewableQueues( Authority $viewer ): array {
		if ( $viewer->getBlock()?->isSitewide() ) {
			return [];
		}

		$viewableQueues = [];
		foreach ( $this->enabledQueues as $queue ) {
			if ( !$viewer->isAllowedAll( ...$queue->getViewRights() ) ) {
				continue;
			}
			if (
				$queue === AbuseReviewAccountQueue::FLAGGED_EDITS &&
				$this->enabledTagsProvider->getViewableReviewableTags( $viewer ) === []
			) {
				continue;
			}
			$viewableQueues[] = $queue;
		}

		return $viewableQueues;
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
