<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview;

use MediaWiki\User\UserIdentity;

readonly class AbuseReviewShownCases {

	/**
	 * @param AbuseReviewCase[] $cases
	 * @param array<int,UserIdentity> $usersByActorId
	 * @param array<int,array<string,int>> $flagCountsByCaseId
	 */
	public function __construct(
		public array $cases,
		public array $usersByActorId,
		public array $flagCountsByCaseId,
	) {
	}
}
