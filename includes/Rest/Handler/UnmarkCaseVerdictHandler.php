<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Rest\Handler;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseState;

/**
 * @internal
 */
class UnmarkCaseVerdictHandler extends CaseVerdictHandler {

	/** @inheritDoc */
	protected function holdsRequestedState( AbuseReviewCase $case ): bool {
		return $case->state === AbuseReviewCaseState::OPEN;
	}

	/** @inheritDoc */
	protected function saveVerdict( AbuseReviewCase $case ): ?string {
		return $this->caseManager->unmarkCaseNoFurtherAction( $case, $this->getAuthority()->getUser() );
	}

	/** @inheritDoc */
	protected function verdictIsSet(): bool {
		return false;
	}
}
