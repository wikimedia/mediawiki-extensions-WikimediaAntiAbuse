<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Services;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Permissions\Authority;

/**
 * Decides who can view the Flagged accounts queue.
 */
class AbuseReviewCaseUserLookup {

	public function __construct(
		private readonly bool $isQueueEnabled,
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

		if ( !$viewer->isAllowedAll( ...AbuseReviewAccountQueue::FLAGGED_ACCOUNTS->getViewRights() ) ) {
			return false;
		}

		return $this->enabledTagsProvider->getViewableReviewableTags( $viewer ) !== [];
	}
}
