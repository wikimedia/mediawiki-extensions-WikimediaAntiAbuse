<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview;

/**
 * Immutable description of the case of one account in one AbuseReview queue.
 */
readonly class AbuseReviewCase {

	/**
	 * @param int $id
	 * @param int $actorId
	 * @param AbuseReviewCaseState $state
	 * @param string $updatedTimestamp In the TS_MW format
	 * @param int $handledByActorId 0 unless a reviewer handled the case
	 * @param AbuseReviewAccountQueue $queue The queue that contains the case
	 */
	public function __construct(
		public int $id,
		public int $actorId,
		public AbuseReviewCaseState $state,
		public string $updatedTimestamp,
		public int $handledByActorId,
		public AbuseReviewAccountQueue $queue = AbuseReviewAccountQueue::FLAGGED_ACCOUNTS,
	) {
	}
}
