<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration\Rest\Handler;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseState;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\FlaggedAccountCaseProperties;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Rest\Handler\MarkCaseVerdictHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Rest\Handler\ReviewVerdictHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseManager;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewCaseUserLookup;
use MediaWiki\Rest\LocalizedHttpException;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use Wikimedia\Message\MessageValue;
use Wikimedia\Rdbms\ReadOnlyMode;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Rest\Handler\MarkCaseVerdictHandler
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Rest\Handler\CaseVerdictHandler
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseManager
 * @group Database
 */
class MarkCaseVerdictHandlerTest extends MediaWikiIntegrationTestCase {

	use HandlerTestTrait;

	private const string OPENED = '20260101000000';
	private const string CHANGED = '20260102000000';
	private const string LATER = '20260103000000';

	private AbuseReviewAccountCaseLookup $caseLookup;
	private AbuseReviewCaseUserLookup $caseUserLookup;
	private AbuseReviewAccountCaseManager $caseManager;
	private ReadOnlyMode $readOnlyMode;
	private UserIdentity $account;
	private User $viewer;
	private AbuseReviewCase $case;

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			'WikimediaAntiAbuseEnableFlaggedAccountsQueue' => true,
			'WikimediaAntiAbuseEnablePersonalInfoTag' => true,
			'WikimediaAntiAbuseEnableVandalismTag' => false,
		] );
		$this->setGroupPermissions( [ 'abuse-review-viewer' => [
			'viewsuppressed' => true,
			'block' => true,
			'deletedhistory' => true,
		] ] );
		$services = $this->getServiceContainer();
		$this->caseLookup = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseLookup' );
		$this->caseUserLookup = $services->get( 'WikimediaAntiAbuseAbuseReviewCaseUserLookup' );
		$this->caseManager = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseManager' );
		$this->readOnlyMode = $services->getReadOnlyMode();
		$services->getActorNormalization()->acquireActorId(
			UserIdentityValue::newExternal( 'imported', 'Offset' ),
			$this->getDb()
		);
		$this->account = $this->getMutableTestUser()->getUserIdentity();
		$this->viewer = $this->getMutableTestUser( [ 'abuse-review-viewer' ] )->getUser();
		ConvertibleTimestamp::setFakeTime( self::OPENED );
		$this->caseManager->openCase(
			$this->account,
			AbuseReviewAccountQueue::FLAGGED_EDITS,
			[
				FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . ChangeTagsHandler::PERSONAL_INFO_TAG =>
					FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD,
			]
		);
		$this->case = $this->caseLookup->getCase( $this->account, AbuseReviewAccountQueue::FLAGGED_EDITS );
	}

	public function testRunMarksCase(): void {
		ConvertibleTimestamp::setFakeTime( self::CHANGED );
		$this->assertSame(
			[ 'case' => $this->case->id, 'noFurtherAction' => true, 'changed' => true, 'updated' => self::CHANGED ],
			$this->executeRequest( ReviewVerdictHandler::NO_FURTHER_ACTION, self::OPENED ),
			'Marking the case returns the verdict and the new update time of the case'
		);
		$this->newSelectQueryBuilder()
			->select( [ 'arc_state', 'arc_handled_by_actor', 'arc_updated_timestamp' ] )
			->from( 'abuse_review_case' )
			->caller( __METHOD__ )
			->assertRowValue(
				[
					AbuseReviewCaseState::HANDLED->value,
					$this->viewer->getActorId(),
					$this->getDb()->timestamp( self::CHANGED ),
				],
				'The viewer handled the case, which was updated now'
			);
	}

	public function testRunKeepsFirstReviewer(): void {
		ConvertibleTimestamp::setFakeTime( self::CHANGED );
		$firstReviewer = $this->getTestSysop()->getUser();
		$this->caseManager->markCaseNoFurtherAction( $this->case, $firstReviewer );
		ConvertibleTimestamp::setFakeTime( self::LATER );

		$this->assertSame(
			[ 'case' => $this->case->id, 'noFurtherAction' => true, 'changed' => false, 'updated' => self::CHANGED ],
			$this->executeRequest( ReviewVerdictHandler::NO_FURTHER_ACTION, self::OPENED ),
			'Marking a case that another reviewer marked returns the verdict and the update time of that mark'
		);
		$this->newSelectQueryBuilder()
			->select( [ 'arc_handled_by_actor', 'arc_updated_timestamp' ] )
			->from( 'abuse_review_case' )
			->caller( __METHOD__ )
			->assertRowValue(
				[ $firstReviewer->getActorId(), $this->getDb()->timestamp( self::CHANGED ) ],
				'The case keeps the reviewer who marked it first and the time of that mark'
			);
	}

	/** @dataProvider provideRejectedRequests */
	public function testRunRejectsRequest(
		string $verdict,
		callable $arrange,
		string $updated,
		int $expectedCode,
		string $expectedMessage
	): void {
		ConvertibleTimestamp::setFakeTime( self::CHANGED );
		$arrange( $this );

		$this->expectExceptionObject(
			new LocalizedHttpException( new MessageValue( $expectedMessage ), $expectedCode )
		);
		$this->executeRequest( $verdict, $updated );
	}

	public static function provideRejectedRequests(): array {
		return [
			'False positive verdict' => [
				'verdict' => ReviewVerdictHandler::FALSE_POSITIVE,
				'arrange' => static fn () => null,
				'updated' => self::OPENED,
				'expectedCode' => 400,
				'expectedMessage' => 'paramvalidator-badvalue-enumnotmulti',
			],
			'Read-only wiki' => [
				'verdict' => ReviewVerdictHandler::NO_FURTHER_ACTION,
				'arrange' => static function ( self $test ): void {
					$test->readOnlyMode = $test->createMock( ReadOnlyMode::class );
					$test->readOnlyMode->expects( $test->once() )
						->method( 'getReason' )
						->with( AbuseReviewAccountCaseLookup::VIRTUAL_DB_DOMAIN )
						->willReturn( 'Maintenance' );
				},
				'updated' => self::OPENED,
				'expectedCode' => 503,
				'expectedMessage' => 'readonlytext',
			],
			'Blocked viewer' => [
				'verdict' => ReviewVerdictHandler::NO_FURTHER_ACTION,
				'arrange' => static fn ( self $test ) => $test->getServiceContainer()->getDatabaseBlockStore()
					->insertBlockWithParams( [
						'targetUser' => $test->viewer,
						'by' => $test->getTestSysop()->getUser(),
					] ),
				'updated' => self::OPENED,
				'expectedCode' => 403,
				'expectedMessage' => 'wikimediaantiabuse-api-review-blocked',
			],
			'Anonymous viewer' => [
				'verdict' => ReviewVerdictHandler::NO_FURTHER_ACTION,
				'arrange' => static fn ( self $test ) => $test->viewer = new User(),
				'updated' => self::OPENED,
				'expectedCode' => 401,
				'expectedMessage' => 'wikimediaantiabuse-api-case-permission-denied',
			],
			'Viewer without the rights of the queue' => [
				'verdict' => ReviewVerdictHandler::NO_FURTHER_ACTION,
				'arrange' => static fn ( self $test ) => $test->overrideUserPermissions( $test->viewer, [] ),
				'updated' => self::OPENED,
				'expectedCode' => 403,
				'expectedMessage' => 'wikimediaantiabuse-api-case-permission-denied',
			],
			'Unknown case' => [
				'verdict' => ReviewVerdictHandler::NO_FURTHER_ACTION,
				'arrange' => static fn ( self $test ) => $test->case = new AbuseReviewCase(
					$test->case->id + 1, $test->case->actorId, $test->case->state, $test->case->updatedTimestamp, 0
				),
				'updated' => self::OPENED,
				'expectedCode' => 404,
				'expectedMessage' => 'wikimediaantiabuse-api-case-not-found',
			],
			'Account blocked indefinitely' => [
				'verdict' => ReviewVerdictHandler::NO_FURTHER_ACTION,
				'arrange' => static fn ( self $test ) => $test->getServiceContainer()->getDatabaseBlockStore()
					->insertBlockWithParams( [ 'targetUser' => $test->account, 'by' => $test->viewer ] ),
				'updated' => self::OPENED,
				'expectedCode' => 404,
				'expectedMessage' => 'wikimediaantiabuse-api-case-not-found',
			],
			'Case changed since the page loaded' => [
				'verdict' => ReviewVerdictHandler::NO_FURTHER_ACTION,
				'arrange' => static fn ( self $test ) => $test->caseManager->closeCase( $test->case ),
				'updated' => self::OPENED,
				'expectedCode' => 409,
				'expectedMessage' => 'wikimediaantiabuse-api-case-changed',
			],
			'Case under the threshold of the viewable flags' => [
				'verdict' => ReviewVerdictHandler::NO_FURTHER_ACTION,
				'arrange' => static fn ( self $test ) => $test->caseManager->reopenCase( $test->case, [
					FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . ChangeTagsHandler::PERSONAL_INFO_TAG =>
						FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD - 1,
					FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . ChangeTagsHandler::VANDALISM_TAG => 1,
				] ),
				'updated' => self::CHANGED,
				'expectedCode' => 404,
				'expectedMessage' => 'wikimediaantiabuse-api-case-not-found',
			],
			'Case changed after it was read' => [
				'verdict' => ReviewVerdictHandler::NO_FURTHER_ACTION,
				'arrange' => static fn ( self $test ) => $test->caseManager = $test->createConfiguredMock(
					AbuseReviewAccountCaseManager::class,
					[ 'markCaseNoFurtherAction' => null ]
				),
				'updated' => self::OPENED,
				'expectedCode' => 409,
				'expectedMessage' => 'wikimediaantiabuse-api-case-changed',
			],
		];
	}

	/** Returns the JSON body of the response to the request of the viewer. */
	private function executeRequest( string $verdict, string $updated ): array {
		return $this->executeHandlerAndGetBodyData(
			new MarkCaseVerdictHandler(
				$this->caseLookup, $this->caseUserLookup, $this->caseManager, $this->readOnlyMode
			),
			new RequestData( [
				'method' => 'POST',
				'pathParams' => [ 'case' => $this->case->id, 'verdict' => $verdict ],
				'headers' => [ 'Content-Type' => 'application/json' ],
				'bodyContents' => json_encode( [ 'updated' => $updated ] ),
			] ),
			authority: $this->viewer
		);
	}
}
