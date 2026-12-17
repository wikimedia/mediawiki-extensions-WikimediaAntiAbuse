<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration\Services;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseOffset;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseState;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\FlaggedAccountCaseProperties;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseManager;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseOffset
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseState
 * @group Database
 */
class AbuseReviewAccountCaseLookupTest extends MediaWikiIntegrationTestCase {

	private const AbuseReviewAccountQueue QUEUE = AbuseReviewAccountQueue::FLAGGED_EDITS;
	private const int OTHER_QUEUE_ID = 2;
	private const string NOW = '20261103120000';

	private AbuseReviewAccountCaseLookup $caseLookup;
	private AbuseReviewAccountCaseManager $caseManager;

	protected function setUp(): void {
		parent::setUp();

		$services = $this->getServiceContainer();
		$this->caseLookup = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseLookup' );
		$this->caseManager = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseManager' );
		// Makes the actor IDs differ from the user IDs and the case IDs.
		$services->getActorNormalization()->acquireActorId(
			UserIdentityValue::newExternal( 'imported', 'Offset' ),
			$this->getDb()
		);
	}

	public function testGetCaseForUserWithoutActor(): void {
		$this->assertNull(
			$this->caseLookup->getCase( UserIdentityValue::newRegistered( 123456, 'NoActorUser' ), self::QUEUE ),
			'A user who has no actor has no case'
		);
	}

	public function testGetCaseWhenUserHasNoCaseInQueue(): void {
		$user = $this->getTestUser()->getUser();
		$this->caseManager->openCase( $user, self::QUEUE, [] );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'abuse_review_case' )
			->set( [ 'arc_queue_id' => self::OTHER_QUEUE_ID ] )
			->where( [ 'arc_actor' => $user->getActorId() ] )
			->caller( __METHOD__ )
			->execute();
		$this->caseManager->openCase( $this->getTestSysop()->getUser(), self::QUEUE, [] );

		$this->assertNull(
			$this->caseLookup->getCase( $user, self::QUEUE ),
			'The case of the user in another queue and the case of another user in the queue are not returned'
		);
	}

	public function testGetCaseByIdFromPrimaryWithoutQueues(): void {
		$this->caseManager->openCase( $this->getTestUser()->getUser(), self::QUEUE, [] );

		$this->assertNull(
			$this->caseLookup->getCaseByIdFromPrimary( $this->getCaseId(), [] ),
			'No case is found when no queue is given'
		);
	}

	public function testGetCaseByIdFromPrimaryInAnotherQueue(): void {
		$this->caseManager->openCase( $this->getTestUser()->getUser(), self::QUEUE, [] );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'abuse_review_case' )
			->set( [ 'arc_queue_id' => self::OTHER_QUEUE_ID ] )
			->where( [ 'arc_id' => $this->getCaseId() ] )
			->caller( __METHOD__ )
			->execute();

		$this->assertNull(
			$this->caseLookup->getCaseByIdFromPrimary( $this->getCaseId(), [ self::QUEUE ] ),
			'No case is found when the case is in another queue'
		);
	}

	/** @dataProvider provideCaseStates */
	public function testGetCase( AbuseReviewCaseState $state, int $handledByActorId ): void {
		ConvertibleTimestamp::setFakeTime( self::NOW );
		$user = $this->getTestUser()->getUser();
		$this->caseManager->openCase( $user, self::QUEUE, [] );
		$caseId = $this->getCaseId();
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'abuse_review_case' )
			->set( [ 'arc_state' => $state->value, 'arc_handled_by_actor' => $handledByActorId ] )
			->where( [ 'arc_id' => $caseId ] )
			->caller( __METHOD__ )
			->execute();

		$this->assertEquals(
			new AbuseReviewCase( $caseId, $user->getActorId(), $state, self::NOW, $handledByActorId ),
			$this->caseLookup->getCase( $user, self::QUEUE ),
			'The case has the ID, actor, state, last update time and handling reviewer of its row'
		);
	}

	public static function provideCaseStates(): array {
		return [
			'Open case' => [ 'state' => AbuseReviewCaseState::OPEN, 'handledByActorId' => 0 ],
			'Handled case' => [ 'state' => AbuseReviewCaseState::HANDLED, 'handledByActorId' => 7 ],
		];
	}

	/** @dataProvider provideGetCases */
	public function testGetCases(
		AbuseReviewCaseState $state,
		array $flags,
		int $limit,
		string|null $offsetFixture,
		array $expectedFixtures
	): void {
		$countPrefix = FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX;
		$threshold = FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD;
		$vandalismCounts = [ $countPrefix . ChangeTagsHandler::VANDALISM_TAG => $threshold ];
		$cases = [
			'tiedFirst' => $this->openCaseAt( '20261102000000', properties: $vandalismCounts ),
			'tiedSecond' => $this->openCaseAt( '20261102000000', properties: $vandalismCounts ),
			'oldest' => $this->openCaseAt( '20261101000000', properties: $vandalismCounts ),
			'handled' => $this->openCaseAt( '20261103000000', AbuseReviewCaseState::HANDLED, $vandalismCounts, 7 ),
			'closedByBlock' => $this->openCaseAt( self::NOW, AbuseReviewCaseState::HANDLED, $vandalismCounts ),
			'vandalismAndLinkSpam' => $this->openCaseAt( '20261104000000', properties: [
				$countPrefix . ChangeTagsHandler::VANDALISM_TAG => $threshold - 1,
				$countPrefix . ChangeTagsHandler::LINK_SPAM_TAG => 1,
			] ),
			'personalInfo' => $this->openCaseAt( '20261105000000', properties: [
				$countPrefix . ChangeTagsHandler::PERSONAL_INFO_TAG => $threshold,
			] ),
		];
		$otherQueueCase = $this->openCaseAt( '20261103000000', properties: $vandalismCounts );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'abuse_review_case' )
			->set( [ 'arc_queue_id' => self::OTHER_QUEUE_ID ] )
			->where( [ 'arc_id' => $otherQueueCase->id ] )
			->caller( __METHOD__ )
			->execute();
		$offset = $offsetFixture === null
			? null
			: new AbuseReviewCaseOffset( $cases[$offsetFixture]->updatedTimestamp, $cases[$offsetFixture]->id );
		$expectedCases = [];
		foreach ( $expectedFixtures as $fixture ) {
			$expectedCases[] = $cases[$fixture];
		}

		$this->assertEquals(
			$expectedCases,
			$this->caseLookup->getCases( self::QUEUE, $state, $flags, $limit, $offset ),
			'The lookup returns the cases of the queue in the state, handled ones only with a reviewer, whose counts '
				. 'of the given flags reach the threshold, most recently updated first, from the offset'
		);
	}

	public static function provideGetCases(): array {
		return [
			'Handled cases' => [
				'state' => AbuseReviewCaseState::HANDLED,
				'flags' => [ ChangeTagsHandler::VANDALISM_TAG ],
				'limit' => 10,
				'offsetFixture' => null,
				'expectedFixtures' => [ 'handled' ],
			],
			'Open cases up to the limit' => [
				'state' => AbuseReviewCaseState::OPEN,
				'flags' => [ ChangeTagsHandler::VANDALISM_TAG ],
				'limit' => 2,
				'offsetFixture' => null,
				'expectedFixtures' => [ 'tiedSecond', 'tiedFirst' ],
			],
			'Open cases from an offset that has the time of another case' => [
				'state' => AbuseReviewCaseState::OPEN,
				'flags' => [ ChangeTagsHandler::VANDALISM_TAG ],
				'limit' => 10,
				'offsetFixture' => 'tiedFirst',
				'expectedFixtures' => [ 'tiedFirst', 'oldest' ],
			],
			'Open cases whose counts of two given flags add up to the threshold' => [
				'state' => AbuseReviewCaseState::OPEN,
				'flags' => [ ChangeTagsHandler::VANDALISM_TAG, ChangeTagsHandler::LINK_SPAM_TAG ],
				'limit' => 10,
				'offsetFixture' => null,
				'expectedFixtures' => [ 'vandalismAndLinkSpam', 'tiedSecond', 'tiedFirst', 'oldest' ],
			],
			'Open cases at the threshold of the given flag, without the cases at the threshold of another flag' => [
				'state' => AbuseReviewCaseState::OPEN,
				'flags' => [ ChangeTagsHandler::PERSONAL_INFO_TAG ],
				'limit' => 10,
				'offsetFixture' => null,
				'expectedFixtures' => [ 'personalInfo' ],
			],
			'No flags' => [
				'state' => AbuseReviewCaseState::OPEN,
				'flags' => [],
				'limit' => 10,
				'offsetFixture' => null,
				'expectedFixtures' => [],
			],
		];
	}

	public function testGetCaseProperties(): void {
		$this->caseManager->openCase(
			$this->getTestUser()->getUser(),
			self::QUEUE,
			[ 'flagged_edit_count' => 3, 'edit_count' => 0, 'last_decision_timestamp' => (int)self::NOW ]
		);

		$properties = $this->caseLookup->getCaseProperties( $this->getCaseId() );

		$this->assertArrayEquals(
			[ 'flagged_edit_count' => 3, 'edit_count' => 0, 'last_decision_timestamp' => (int)self::NOW ],
			$properties,
			named: true,
			message: 'The lookup returns the value of each property of the case, keyed by property name'
		);
		$this->assertContainsOnly( 'int', $properties, message: 'Each property value is an integer' );
	}

	public function testGetPropertiesOfCases(): void {
		$firstCaseId = $this->openCaseAt( self::NOW, properties: [ 'flagged_edit_count' => 3, 'edit_count' => 0 ] )->id;
		$secondCaseId = $this->openCaseAt( self::NOW, properties: [ 'flagged_edit_count' => 4 ] )->id;
		$caseIdWithoutProperties = $this->openCaseAt( self::NOW )->id;
		$this->openCaseAt( self::NOW, properties: [ 'flagged_edit_count' => 5 ] );

		$this->assertArrayEquals(
			[
				$firstCaseId => [ 'flagged_edit_count' => 3, 'edit_count' => 0 ],
				$secondCaseId => [ 'flagged_edit_count' => 4 ],
			],
			$this->caseLookup->getPropertiesOfCases( [ $firstCaseId, $secondCaseId, $caseIdWithoutProperties ] ),
			named: true,
			message: 'The lookup returns the properties of each given case that has properties, keyed by case ID'
		);
	}

	public function testGetActorIdsOfUsernames(): void {
		$user = $this->getTestUser()->getUser();

		$this->assertSame(
			[ $user->getActorId() ],
			$this->caseLookup->getActorIdsOfUsernames( [ $user->getName(), 'Unknown account' ] ),
			'The lookup returns the actor ID of each name that has an actor'
		);
	}

	private function getCaseId(): int {
		return (int)$this->newSelectQueryBuilder()
			->select( 'arc_id' )
			->from( 'abuse_review_case' )
			->caller( __METHOD__ )
			->fetchField();
	}

	private function openCaseAt(
		string $timestamp,
		AbuseReviewCaseState $state = AbuseReviewCaseState::OPEN,
		array $properties = [],
		int $handledByActorId = 0
	): AbuseReviewCase {
		ConvertibleTimestamp::setFakeTime( $timestamp );
		$user = $this->getMutableTestUser()->getUser();
		$this->caseManager->openCase( $user, self::QUEUE, $properties );
		$caseId = (int)$this->newSelectQueryBuilder()
			->select( 'arc_id' )
			->from( 'abuse_review_case' )
			->where( [ 'arc_actor' => $user->getActorId() ] )
			->caller( __METHOD__ )
			->fetchField();
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'abuse_review_case' )
			->set( [ 'arc_state' => $state->value, 'arc_handled_by_actor' => $handledByActorId ] )
			->where( [ 'arc_id' => $caseId ] )
			->caller( __METHOD__ )
			->execute();

		return new AbuseReviewCase( $caseId, $user->getActorId(), $state, $timestamp, $handledByActorId );
	}
}
