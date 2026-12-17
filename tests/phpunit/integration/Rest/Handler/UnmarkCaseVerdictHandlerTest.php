<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration\Rest\Handler;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\FlaggedAccountCaseProperties;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Rest\Handler\ReviewVerdictHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Rest\Handler\UnmarkCaseVerdictHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseManager;
use MediaWiki\Rest\LocalizedHttpException;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use Wikimedia\Message\MessageValue;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Rest\Handler\UnmarkCaseVerdictHandler
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Rest\Handler\CaseVerdictHandler
 * @group Database
 */
class UnmarkCaseVerdictHandlerTest extends MediaWikiIntegrationTestCase {

	use HandlerTestTrait;

	private const string OPENED = '20260101000000';
	private const string CHANGED = '20260102000000';

	private AbuseReviewAccountCaseLookup $caseLookup;
	private AbuseReviewAccountCaseManager $caseManager;
	private User $viewer;
	private AbuseReviewCase $case;

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			'WikimediaAntiAbuseEnableFlaggedAccountsQueue' => true,
			'WikimediaAntiAbuseEnablePersonalInfoTag' => true,
		] );
		$this->setGroupPermissions( [ 'abuse-review-viewer' => [
			'viewsuppressed' => true,
			'block' => true,
			'deletedhistory' => true,
		] ] );
		$services = $this->getServiceContainer();
		$this->caseLookup = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseLookup' );
		$this->caseManager = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseManager' );
		$services->getActorNormalization()->acquireActorId(
			UserIdentityValue::newExternal( 'imported', 'Offset' ),
			$this->getDb()
		);
		$account = $this->getTestUser()->getUserIdentity();
		$this->viewer = $this->getTestUser( [ 'abuse-review-viewer' ] )->getUser();
		ConvertibleTimestamp::setFakeTime( self::OPENED );
		$this->caseManager->openCase(
			$account,
			AbuseReviewAccountQueue::FLAGGED_EDITS,
			[
				FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . ChangeTagsHandler::PERSONAL_INFO_TAG =>
					FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD,
			]
		);
		$this->case = $this->caseLookup->getCase( $account, AbuseReviewAccountQueue::FLAGGED_EDITS );
	}

	public function testRunUnmarksCase(): void {
		$this->caseManager->markCaseNoFurtherAction( $this->case, $this->getTestSysop()->getUser() );
		ConvertibleTimestamp::setFakeTime( self::CHANGED );

		$this->assertSame(
			[ 'case' => $this->case->id, 'noFurtherAction' => false, 'changed' => true, 'updated' => self::CHANGED ],
			$this->executeRequest( self::OPENED ),
			'Sending the case back returns the removed verdict and the new update time of the case'
		);
		$this->newSelectQueryBuilder()
			->select( 'arc_handled_by_actor' )
			->from( 'abuse_review_case' )
			->caller( __METHOD__ )
			->assertFieldValue( $this->viewer->getActorId(), 'The case records the viewer as who sent it back' );
	}

	public function testRunDoesNotChangeAlreadyOpenCase(): void {
		$this->assertSame(
			[ 'case' => $this->case->id, 'noFurtherAction' => false, 'changed' => false, 'updated' => self::OPENED ],
			$this->executeRequest( self::CHANGED ),
			'Sending back a case that is already open returns the update time of the case'
		);
	}

	/** @dataProvider provideRejectedRequests */
	public function testRunRejectsClosedOrStaleCase( callable $arrange, string $updated ): void {
		ConvertibleTimestamp::setFakeTime( self::CHANGED );
		$arrange( $this );

		$this->expectExceptionObject(
			new LocalizedHttpException( new MessageValue( 'wikimediaantiabuse-api-case-changed' ), 409 )
		);
		$this->executeRequest( $updated );
	}

	public static function provideRejectedRequests(): array {
		return [
			'Case closed by a block or a lock' => [
				'arrange' => static fn ( self $test ) => $test->caseManager->closeCase( $test->case ),
				'updated' => self::CHANGED,
			],
			'Case changed since the page loaded' => [
				'arrange' => static fn ( self $test ) => $test->caseManager->markCaseNoFurtherAction(
					$test->case, $test->getTestSysop()->getUser()
				),
				'updated' => self::OPENED,
			],
		];
	}

	/** Returns the JSON body of the response to the request of the viewer. */
	private function executeRequest( string $updated ): array {
		$services = $this->getServiceContainer();

		return $this->executeHandlerAndGetBodyData(
			new UnmarkCaseVerdictHandler(
				$this->caseLookup,
				$services->get( 'WikimediaAntiAbuseAbuseReviewCaseUserLookup' ),
				$this->caseManager,
				$services->getReadOnlyMode()
			),
			new RequestData( [
				'method' => 'POST',
				'pathParams' => [ 'case' => $this->case->id, 'verdict' => ReviewVerdictHandler::NO_FURTHER_ACTION ],
				'headers' => [ 'Content-Type' => 'application/json' ],
				'bodyContents' => json_encode( [ 'updated' => $updated ] ),
			] ),
			authority: $this->viewer
		);
	}
}
