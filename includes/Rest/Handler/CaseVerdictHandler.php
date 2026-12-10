<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Rest\Handler;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\FlaggedAccountCaseProperties;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseManager;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewCaseUserLookup;
use MediaWiki\Rest\LocalizedHttpException;
use MediaWiki\Rest\Response;
use MediaWiki\Rest\SimpleHandler;
use MediaWiki\Rest\TokenAwareHandlerTrait;
use Wikimedia\Message\MessageValue;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\ParamValidator\TypeDef\TimestampDef;
use Wikimedia\Rdbms\ReadOnlyMode;
use Wikimedia\Timestamp\TimestampFormat;

/**
 * @internal
 */
abstract class CaseVerdictHandler extends SimpleHandler {

	use TokenAwareHandlerTrait;

	private const int HTTP_UNAUTHORIZED = 401;
	private const int HTTP_FORBIDDEN = 403;
	private const int HTTP_NOT_FOUND = 404;
	private const int HTTP_CONFLICT = 409;
	private const int HTTP_SERVICE_UNAVAILABLE = 503;

	public function __construct(
		private readonly AbuseReviewAccountCaseLookup $caseLookup,
		private readonly AbuseReviewCaseUserLookup $caseUserLookup,
		protected readonly AbuseReviewAccountCaseManager $caseManager,
		private readonly ReadOnlyMode $readOnlyMode,
	) {
	}

	/**
	 * Returns whether the case is already in the state that this endpoint sets.
	 */
	abstract protected function holdsRequestedState( AbuseReviewCase $case ): bool;

	/**
	 * Saves the verdict change and returns the new TS_MW update time, or null if the case changed since it was read.
	 */
	abstract protected function saveVerdict( AbuseReviewCase $case ): ?string;

	/**
	 * Returns whether this endpoint sets the verdict, rather than removes it.
	 */
	abstract protected function verdictIsSet(): bool;

	public function run( int $caseId, string $verdict ): Response {
		$this->validateToken();
		$this->assertCanReview();
		$case = $this->getShownCase( $caseId );
		$holdsRequestedState = $this->holdsRequestedState( $case );
		$updatedTimestamp = $holdsRequestedState ? $case->updatedTimestamp : $this->applyVerdict( $case );

		return $this->getResponseFactory()->createJson( [
			'case' => $caseId,
			ReviewVerdictHandler::RESPONSE_FIELDS[$verdict] => $this->verdictIsSet(),
			'changed' => !$holdsRequestedState,
			'updated' => $updatedTimestamp,
		] );
	}

	/**
	 * Throws unless the case tables are writable and the performer can review the flagged edits queue.
	 */
	private function assertCanReview(): void {
		$readOnlyReason = $this->readOnlyMode->getReason( AbuseReviewAccountCaseLookup::VIRTUAL_DB_DOMAIN );
		if ( $readOnlyReason ) {
			throw new LocalizedHttpException(
				new MessageValue( 'readonlytext', [ $readOnlyReason ] ),
				self::HTTP_SERVICE_UNAVAILABLE
			);
		}

		$authority = $this->getAuthority();
		if ( $authority->getBlock()?->isSitewide() ) {
			throw new LocalizedHttpException(
				new MessageValue( 'wikimediaantiabuse-api-review-blocked' ),
				self::HTTP_FORBIDDEN
			);
		}

		if ( !$this->caseUserLookup->canViewQueue( $authority ) ) {
			throw new LocalizedHttpException(
				new MessageValue( 'wikimediaantiabuse-api-case-permission-denied' ),
				$authority->getUser()->isRegistered() ? self::HTTP_FORBIDDEN : self::HTTP_UNAUTHORIZED
			);
		}
	}

	/**
	 * Returns the case from the primary database if the performer can see it in the Flagged accounts list.
	 */
	private function getShownCase( int $caseId ): AbuseReviewCase {
		$case = $this->caseLookup->getCaseByIdFromPrimary( $caseId, AbuseReviewAccountQueue::FLAGGED_EDITS );
		if ( $case ) {
			$shownCases = $this->caseUserLookup->getShownCases( [ $case ], $this->getAuthority() );
			$flagCount = array_sum( $shownCases->flagCountsByCaseId[$case->id] ?? [] );
			if (
				$shownCases->cases &&
				$flagCount >= FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD
			) {
				return $case;
			}
		}

		throw new LocalizedHttpException(
			new MessageValue( 'wikimediaantiabuse-api-case-not-found' ),
			self::HTTP_NOT_FOUND
		);
	}

	/**
	 * Applies the verdict to the case and returns its new TS_MW update time.
	 */
	private function applyVerdict( AbuseReviewCase $case ): string {
		$this->assertCaseIsUnchanged( $case );
		$updatedTimestamp = $this->saveVerdict( $case );
		if ( $updatedTimestamp === null ) {
			throw new LocalizedHttpException(
				new MessageValue( 'wikimediaantiabuse-api-case-changed' ),
				self::HTTP_CONFLICT
			);
		}

		return $updatedTimestamp;
	}

	/**
	 * Throws unless the case is as the page showed it.
	 */
	private function assertCaseIsUnchanged( AbuseReviewCase $case ): void {
		if ( $this->getValidatedBodyArray()['updated'] !== $case->updatedTimestamp ) {
			throw new LocalizedHttpException(
				new MessageValue( 'wikimediaantiabuse-api-case-changed' ),
				self::HTTP_CONFLICT
			);
		}
	}

	public function getParamSettings(): array {
		return [
			'case' => [
				self::PARAM_SOURCE => 'path',
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => true,
			],
			'verdict' => [
				self::PARAM_SOURCE => 'path',
				ParamValidator::PARAM_TYPE => [ ReviewVerdictHandler::NO_FURTHER_ACTION ],
				ParamValidator::PARAM_REQUIRED => true,
			],
		];
	}

	public function getBodyParamSettings(): array {
		return [
			'updated' => [
				self::PARAM_SOURCE => 'body',
				ParamValidator::PARAM_TYPE => 'timestamp',
				ParamValidator::PARAM_REQUIRED => true,
				TimestampDef::PARAM_TIMESTAMP_FORMAT => TimestampFormat::MW,
			],
		] + $this->getTokenParamDefinition();
	}
}
