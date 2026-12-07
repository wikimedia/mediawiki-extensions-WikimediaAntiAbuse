<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview;

/**
 * Immutable description of the filters that select the cases an AbuseReview account queue shows.
 * @newable
 */
readonly class AbuseReviewAccountQueueFilters {

	public function __construct(
		/** @var string[] */
		public array $usernames = [],
		public bool $includeReviewedCases = false,
	) {
	}
}
