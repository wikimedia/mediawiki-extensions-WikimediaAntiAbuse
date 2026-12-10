<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration\Services;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseState;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseManager;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseManager
 * @group Database
 */
class AbuseReviewAccountCaseManagerTest extends MediaWikiIntegrationTestCase {

	private const AbuseReviewAccountQueue QUEUE = AbuseReviewAccountQueue::FLAGGED_EDITS;
	private const int OTHER_QUEUE_ID = 2;
	private const string NOW = '20260101000000';
	private const string LATER = '20260102000000';

	private AbuseReviewAccountCaseManager $caseManager;
	private User $user;

	protected function setUp(): void {
		parent::setUp();

		$services = $this->getServiceContainer();
		$this->caseManager = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseManager' );
		$this->user = $this->getTestUser()->getUser();
	}

	public function testOpenCaseCreatesOpenCase(): void {
		ConvertibleTimestamp::setFakeTime( self::NOW );

		$this->caseManager->openCase( $this->user, self::QUEUE, [ 'flagged_edit_count' => 3, 'edit_count' => 7 ] );

		$this->assertEquals(
			[
				'arc_actor' => $this->user->getActorId(),
				'arc_queue_id' => self::QUEUE->getId(),
				'arc_state' => AbuseReviewCaseState::OPEN->value,
				'arc_updated_timestamp' => $this->getDb()->timestamp( self::NOW ),
				'arc_handled_by_actor' => 0,
			],
			(array)$this->newSelectQueryBuilder()
				->select( [
					'arc_actor', 'arc_queue_id', 'arc_state', 'arc_updated_timestamp', 'arc_handled_by_actor',
				] )
				->from( 'abuse_review_case' )
				->caller( __METHOD__ )
				->fetchRow(),
			'The case of the user in the queue is open, has no handler and was updated now'
		);
		$this->assertArrayEquals(
			[ 'flagged_edit_count' => 3, 'edit_count' => 7 ],
			$this->getProperties( $this->user, self::QUEUE->getId() ),
			named: true,
			message: 'The case has the given properties'
		);
	}

	public function testOpenCaseLeavesOtherCasesAlone(): void {
		$otherUser = $this->getTestSysop()->getUser();
		$this->caseManager->openCase( $this->user, self::QUEUE, [ 'flagged_edit_count' => 1 ] );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'abuse_review_case' )
			->set( [ 'arc_queue_id' => self::OTHER_QUEUE_ID ] )
			->where( [ 'arc_actor' => $this->user->getActorId() ] )
			->caller( __METHOD__ )
			->execute();
		$this->caseManager->openCase( $otherUser, self::QUEUE, [ 'flagged_edit_count' => 2 ] );

		$this->caseManager->openCase( $this->user, self::QUEUE, [ 'flagged_edit_count' => 3 ] );

		$this->assertSame(
			[ 'flagged_edit_count' => 1 ],
			$this->getProperties( $this->user, self::OTHER_QUEUE_ID ),
			'The case of the user in another queue keeps its properties'
		);
		$this->assertSame(
			[ 'flagged_edit_count' => 2 ],
			$this->getProperties( $otherUser, self::QUEUE->getId() ),
			'The case of another user in the queue keeps its properties'
		);
		$this->assertSame(
			[ 'flagged_edit_count' => 3 ],
			$this->getProperties( $this->user, self::QUEUE->getId() ),
			'The case of the user in the queue gets the given properties'
		);
	}

	public function testOpenCaseUpdatesTheOpenCaseThatAnotherJobOpened(): void {
		$this->caseManager->openCase( $this->user, self::QUEUE, [ 'flagged_edit_count' => 3 ] );

		$this->caseManager->openCase( $this->user, self::QUEUE, [ 'flagged_edit_count' => 4 ] );

		$this->assertSame(
			1,
			$this->newSelectQueryBuilder()
				->from( 'abuse_review_case' )
				->caller( __METHOD__ )
				->fetchRowCount(),
			'The user still has one case in the queue'
		);
		$this->assertSame(
			[ 'flagged_edit_count' => 4 ],
			$this->getProperties( $this->user, self::QUEUE->getId() ),
			'The open case gets the new properties'
		);
	}

	public function testOpenCaseKeepsACaseWithADecision(): void {
		$this->caseManager->openCase( $this->user, self::QUEUE, [ 'flagged_edit_count' => 3 ] );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'abuse_review_case' )
			->set( [ 'arc_state' => AbuseReviewCaseState::HANDLED->value ] )
			->where( [ 'arc_actor' => $this->user->getActorId() ] )
			->caller( __METHOD__ )
			->execute();

		$this->caseManager->openCase( $this->user, self::QUEUE, [ 'flagged_edit_count' => 4 ] );

		$this->assertSame(
			1,
			$this->newSelectQueryBuilder()
				->from( 'abuse_review_case' )
				->caller( __METHOD__ )
				->fetchRowCount(),
			'The user still has one case in the queue'
		);
		$this->assertSame(
			AbuseReviewCaseState::HANDLED->value,
			(int)$this->newSelectQueryBuilder()
				->select( 'arc_state' )
				->from( 'abuse_review_case' )
				->caller( __METHOD__ )
				->fetchField(),
			'The case keeps its state'
		);
		$this->assertSame(
			[ 'flagged_edit_count' => 3 ],
			$this->getProperties( $this->user, self::QUEUE->getId() ),
			'The case keeps its properties'
		);
	}

	public function testReopenCaseOpensHandledCaseAgainAndSetsTheGivenProperties(): void {
		$this->caseManager->openCase( $this->user, self::QUEUE, [ 'flagged_edit_count' => 3, 'edit_count' => 7 ] );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'abuse_review_case' )
			->set( [
				'arc_state' => AbuseReviewCaseState::HANDLED->value,
				'arc_handled_by_actor' => $this->getTestSysop()->getUser()->getActorId(),
			] )
			->where( [ 'arc_actor' => $this->user->getActorId() ] )
			->caller( __METHOD__ )
			->execute();
		$case = $this->getServiceContainer()->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseLookup' )
			->getCase( $this->user, self::QUEUE );

		ConvertibleTimestamp::setFakeTime( self::NOW );
		$isReopened = $this->caseManager->reopenCase( $case, [ 'flagged_edit_count' => 4, 'block_count' => 1 ] );

		$this->assertTrue( $isReopened, 'Opening the case again returns true' );

		$this->assertEquals(
			[
				'arc_id' => $case->id,
				'arc_state' => AbuseReviewCaseState::OPEN->value,
				'arc_updated_timestamp' => $this->getDb()->timestamp( self::NOW ),
				'arc_handled_by_actor' => 0,
			],
			(array)$this->newSelectQueryBuilder()
				->select( [ 'arc_id', 'arc_state', 'arc_updated_timestamp', 'arc_handled_by_actor' ] )
				->from( 'abuse_review_case' )
				->caller( __METHOD__ )
				->fetchRow(),
			'The handled case is open again, with no handler and the time of the update'
		);
		$this->assertArrayEquals(
			[ 'flagged_edit_count' => 4, 'edit_count' => 7, 'block_count' => 1 ],
			$this->getProperties( $this->user, self::QUEUE->getId() ),
			named: true,
			message: 'A given property is inserted or replaced, and a property that is not given keeps its value'
		);
	}

	public function testReopenCaseLeavesOtherCasesAlone(): void {
		$otherUser = $this->getTestSysop()->getUser();
		$this->caseManager->openCase( $otherUser, self::QUEUE, [ 'flagged_edit_count' => 2 ] );
		$this->caseManager->openCase( $this->user, self::QUEUE, [ 'flagged_edit_count' => 3 ] );
		$case = $this->getServiceContainer()->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseLookup' )
			->getCase( $this->user, self::QUEUE );

		ConvertibleTimestamp::setFakeTime( self::NOW );
		$this->caseManager->reopenCase( $case, [ 'flagged_edit_count' => 4 ] );

		$this->assertEquals(
			[ $case->id ],
			$this->newSelectQueryBuilder()
				->select( 'arc_id' )
				->from( 'abuse_review_case' )
				->where( [ 'arc_updated_timestamp' => $this->getDb()->timestamp( self::NOW ) ] )
				->caller( __METHOD__ )
				->fetchFieldValues(),
			'Only the given case gets the time of the update'
		);
		$this->assertSame(
			[ 'flagged_edit_count' => 2 ],
			$this->getProperties( $otherUser, self::QUEUE->getId() ),
			'The case of another user keeps its properties'
		);
	}

	public function testReopenCaseDoesNotChangeCaseHandledSinceRead(): void {
		$this->caseManager->openCase( $this->user, self::QUEUE, [ 'flagged_edit_count' => 3 ] );
		$case = $this->getCase();
		ConvertibleTimestamp::setFakeTime( self::NOW );
		$this->caseManager->markCaseNoFurtherAction( $case, $this->getTestSysop()->getUser() );

		ConvertibleTimestamp::setFakeTime( self::LATER );
		$isReopened = $this->caseManager->reopenCase(
			new AbuseReviewCase( $case->id, $case->actorId, AbuseReviewCaseState::HANDLED, $case->updatedTimestamp, 0 ),
			[ 'flagged_edit_count' => 4 ]
		);

		$this->assertFalse( $isReopened, 'Opening a case that changed since it was read returns false' );

		$this->newSelectQueryBuilder()
			->select( 'arc_state' )
			->from( 'abuse_review_case' )
			->caller( __METHOD__ )
			->assertFieldValue( AbuseReviewCaseState::HANDLED->value, 'The case stays handled' );
		$this->newSelectQueryBuilder()
			->select( [ 'arcp_name', 'arcp_value' ] )
			->from( 'abuse_review_case_property' )
			->caller( __METHOD__ )
			->assertRowValue( [ 'flagged_edit_count', 3 ], 'The case keeps its counts' );
	}

	public function testCloseCaseHandlesOpenCase(): void {
		$this->caseManager->openCase( $this->user, self::QUEUE, [ 'flagged_edit_count' => 3 ] );
		$case = $this->getCase();

		ConvertibleTimestamp::setFakeTime( self::NOW );
		$this->caseManager->closeCase( $case );

		$this->newSelectQueryBuilder()
			->select( [ 'arc_state', 'arc_updated_timestamp', 'arc_handled_by_actor' ] )
			->from( 'abuse_review_case' )
			->caller( __METHOD__ )
			->assertRowValue(
				[ AbuseReviewCaseState::HANDLED->value, $this->getDb()->timestamp( self::NOW ), 0 ],
				'The case is handled without a reviewer and was updated now'
			);
		$this->assertSame(
			[ 'flagged_edit_count' => 3 ],
			$this->getProperties( $this->user, self::QUEUE->getId() ),
			'Closing the case does not change its properties'
		);
	}

	public function testCloseCaseDoesNotChangeHandledCase(): void {
		$this->caseManager->openCase( $this->user, self::QUEUE, [] );
		$case = $this->getCase();
		$performer = $this->getTestSysop()->getUser();
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'abuse_review_case' )
			->set( [
				'arc_state' => AbuseReviewCaseState::HANDLED->value,
				'arc_updated_timestamp' => $this->getDb()->timestamp( self::NOW ),
				'arc_handled_by_actor' => $performer->getActorId(),
			] )
			->where( [ 'arc_id' => $case->id ] )
			->caller( __METHOD__ )
			->execute();

		ConvertibleTimestamp::setFakeTime( self::LATER );
		$this->caseManager->closeCase( $case );

		$this->newSelectQueryBuilder()
			->select( [ 'arc_state', 'arc_updated_timestamp', 'arc_handled_by_actor' ] )
			->from( 'abuse_review_case' )
			->caller( __METHOD__ )
			->assertRowValue(
				[
					AbuseReviewCaseState::HANDLED->value,
					$this->getDb()->timestamp( self::NOW ),
					$performer->getActorId(),
				],
				'Closing a case that a performer handled since it was read does not change it'
			);
	}

	public function testCloseCaseLeavesOtherCasesAlone(): void {
		$this->caseManager->openCase( $this->getTestSysop()->getUser(), self::QUEUE, [] );
		$this->caseManager->openCase( $this->user, self::QUEUE, [] );
		$case = $this->getCase();

		$this->caseManager->closeCase( $case );

		$this->assertEquals(
			[ $case->id ],
			$this->newSelectQueryBuilder()
				->select( 'arc_id' )
				->from( 'abuse_review_case' )
				->where( [ 'arc_state' => AbuseReviewCaseState::HANDLED->value ] )
				->caller( __METHOD__ )
				->fetchFieldValues(),
			'Only the given case is handled'
		);
	}

	public function testMarkCaseNoFurtherActionDoesNotChangeStaleCase(): void {
		ConvertibleTimestamp::setFakeTime( self::LATER );
		$this->caseManager->openCase( $this->user, self::QUEUE, [] );
		$case = $this->getCase();

		$this->assertNull(
			$this->caseManager->markCaseNoFurtherAction(
				new AbuseReviewCase( $case->id, $case->actorId, $case->state, self::NOW, 0 ),
				$this->getTestSysop()->getUser()
			),
			'Marking a case that changed since it was read returns null'
		);

		$this->newSelectQueryBuilder()
			->select( 'arc_state' )
			->from( 'abuse_review_case' )
			->caller( __METHOD__ )
			->assertFieldValue(
				AbuseReviewCaseState::OPEN->value,
				'The case that changed since it was read stays open'
			);
	}

	public function testUnmarkCaseNoFurtherActionOpensMarkedCase(): void {
		$this->caseManager->openCase( $this->user, self::QUEUE, [] );
		$this->caseManager->markCaseNoFurtherAction( $this->getCase(), $this->getTestSysop()->getUser() );
		$sender = $this->getTestUser( [ 'sysop' ] )->getUser();

		ConvertibleTimestamp::setFakeTime( self::LATER );
		$this->assertSame(
			self::LATER,
			$this->caseManager->unmarkCaseNoFurtherAction( $this->getCase(), $sender ),
			'Sending back a marked case returns the new update time'
		);

		$this->newSelectQueryBuilder()
			->select( [ 'arc_state', 'arc_updated_timestamp', 'arc_handled_by_actor' ] )
			->from( 'abuse_review_case' )
			->caller( __METHOD__ )
			->assertRowValue(
				[ AbuseReviewCaseState::OPEN->value, $this->getDb()->timestamp( self::LATER ), $sender->getActorId() ],
				'The case is open again, with the sender as its reviewer, and was updated now'
			);
	}

	/** @dataProvider provideCasesNotSentBack */
	public function testUnmarkDoesNotChangeCase( callable $arrange ): void {
		$this->caseManager->openCase( $this->user, self::QUEUE, [] );
		ConvertibleTimestamp::setFakeTime( self::LATER );
		$case = $arrange( $this, $this->getCase() );

		$this->assertNull(
			$this->caseManager->unmarkCaseNoFurtherAction( $case, $this->getTestSysop()->getUser() ),
			'Sending back returns null and changes nothing'
		);

		$this->newSelectQueryBuilder()
			->select( 'arc_state' )
			->from( 'abuse_review_case' )
			->caller( __METHOD__ )
			->assertFieldValue( AbuseReviewCaseState::HANDLED->value, 'The case stays handled' );
	}

	public static function provideCasesNotSentBack(): array {
		return [
			'Case closed by a block or a lock' => [
				'arrange' => static function ( self $test, AbuseReviewCase $case ): AbuseReviewCase {
					$test->caseManager->closeCase( $case );

					return $test->getCase();
				},
			],
			'Case marked after it was read' => [
				'arrange' => static function ( self $test, AbuseReviewCase $case ): AbuseReviewCase {
					$test->caseManager->markCaseNoFurtherAction( $case, $test->getTestSysop()->getUser() );

					return $case;
				},
			],
			'Another case with the same state and time' => [
				'arrange' => static function ( self $test, AbuseReviewCase $case ): AbuseReviewCase {
					$test->caseManager->markCaseNoFurtherAction( $case, $test->getTestSysop()->getUser() );
					$markedCase = $test->getCase();

					return new AbuseReviewCase(
						$markedCase->id + 1,
						$markedCase->actorId,
						$markedCase->state,
						$markedCase->updatedTimestamp,
						$markedCase->handledByActorId
					);
				},
			],
		];
	}

	private function getCase(): AbuseReviewCase {
		return $this->getServiceContainer()
			->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseLookup' )
			->getCase( $this->user, self::QUEUE );
	}

	/** @return array<string,int> The value of each property, keyed by property name */
	private function getProperties( User $user, int $queueId ): array {
		$rows = $this->newSelectQueryBuilder()
			->select( [ 'arcp_name', 'arcp_value' ] )
			->from( 'abuse_review_case_property' )
			->join( 'abuse_review_case', null, 'arcp_case_id = arc_id' )
			->where( [
				'arc_actor' => $user->getActorId(),
				'arc_queue_id' => $queueId,
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$properties = [];
		foreach ( $rows as $row ) {
			$properties[$row->arcp_name] = (int)$row->arcp_value;
		}

		return $properties;
	}
}
