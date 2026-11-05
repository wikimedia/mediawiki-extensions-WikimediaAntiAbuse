<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Special;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseOffset;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseState;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewCaseUserLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewEnabledTagsProvider;
use MediaWiki\Permissions\Authority;

/**
 * Gets information about the Flagged accounts tab of Special:AbuseReview for use in displaying a link to the tab.
 */
class FlaggedAccountsTab {

	public function __construct(
		private readonly AbuseReviewAccountCaseLookup $caseLookup,
		private readonly AbuseReviewCaseUserLookup $caseUserLookup,
		private readonly AbuseReviewEnabledTagsProvider $enabledTagsProvider,
	) {
	}

	/**
	 * Returns whether the user can see the queue.
	 */
	public function isVisible( Authority $authority ): bool {
		return $this->caseUserLookup->canViewQueue( $authority );
	}

	/**
	 * Returns the number of open cases the viewer sees, up to the cap plus one, and whether the read limit stopped it.
	 *
	 * @return array{int,bool}
	 */
	public function getCaseCount( Authority $viewer, int $countCap ): array {
		$pageSize = $countCap + 1;
		$count = 0;
		$reads = 0;
		$offset = null;
		$hasMoreCases = true;
		$flags = $this->enabledTagsProvider->getViewableReviewableTags( $viewer );
		while ( $hasMoreCases && $count <= $countCap && $reads < AbuseReviewCaseUserLookup::MAX_CASE_READS ) {
			$cases = $this->caseLookup->getCases(
				AbuseReviewAccountQueue::FLAGGED_ACCOUNTS,
				AbuseReviewCaseState::OPEN,
				$flags,
				$pageSize,
				$offset
			);
			$reads++;
			$count += count( $this->caseUserLookup->getShownCases( $cases, $viewer )->cases );
			$hasMoreCases = count( $cases ) === $pageSize;
			if ( $hasMoreCases ) {
				$lastCase = $cases[$pageSize - 1];
				$offset = new AbuseReviewCaseOffset( $lastCase->updatedTimestamp, $lastCase->id - 1 );
			}
		}

		return [ min( $count, $countCap + 1 ), $hasMoreCases && $count <= $countCap ];
	}
}
