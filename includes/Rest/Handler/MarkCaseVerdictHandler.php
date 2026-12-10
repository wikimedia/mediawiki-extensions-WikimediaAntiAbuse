<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Rest\Handler;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseState;

/**
 * @internal
 */
class MarkCaseVerdictHandler extends CaseVerdictHandler {

	/** @inheritDoc */
	protected function holdsRequestedState( AbuseReviewCase $case ): bool {
		return $case->state === AbuseReviewCaseState::HANDLED && $case->handledByActorId !== 0;
	}

	/** @inheritDoc */
	protected function saveVerdict( AbuseReviewCase $case ): ?string {
		return $this->caseManager->markCaseNoFurtherAction( $case, $this->getAuthority()->getUser() );
	}

	/** @inheritDoc */
	protected function verdictIsSet(): bool {
		return true;
	}
}
