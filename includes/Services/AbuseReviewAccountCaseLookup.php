<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Services;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseOffset;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseState;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\FlaggedAccountCaseProperties;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\UserIdentity;
use stdClass;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\RawSQLExpression;
use Wikimedia\Rdbms\SelectQueryBuilder;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use Wikimedia\Timestamp\TimestampFormat;

/**
 * Reads the cases of the AbuseReview queues.
 */
class AbuseReviewAccountCaseLookup {

	/** The database domain of the abuse_review_case and abuse_review_case_property tables. */
	public const string VIRTUAL_DB_DOMAIN = 'virtual-wikimediaantiabuse';

	private const array CASE_FIELDS = [
		'arc_id',
		'arc_actor',
		'arc_state',
		'arc_updated_timestamp',
		'arc_handled_by_actor',
		'arc_queue_id',
	];

	public function __construct(
		private readonly IConnectionProvider $dbProvider,
		private readonly ActorNormalization $actorNormalization,
	) {
	}

	/**
	 * Returns the case of the user in the queue, or null if the user has no case.
	 */
	public function getCase( UserIdentity $user, AbuseReviewAccountQueue $queue ): ?AbuseReviewCase {
		$actorId = $this->actorNormalization->findActorId( $user, $this->dbProvider->getReplicaDatabase() );
		if ( $actorId === null ) {
			return null;
		}

		return $this->fetchCases( $queue, 1, actorId: $actorId )[0] ?? null;
	}

	/**
	 * Returns the case with the ID in one of the queues from the primary database, or null if there is no such case.
	 *
	 * @param int $caseId
	 * @param AbuseReviewAccountQueue[] $queues
	 */
	public function getCaseByIdFromPrimary( int $caseId, array $queues ): ?AbuseReviewCase {
		if ( !$queues ) {
			return null;
		}

		$queueIds = [];
		foreach ( $queues as $queue ) {
			$queueIds[] = $queue->getId();
		}
		$row = $this->dbProvider->getPrimaryDatabase( self::VIRTUAL_DB_DOMAIN )->newSelectQueryBuilder()
			->select( self::CASE_FIELDS )
			->from( 'abuse_review_case' )
			->where( [ 'arc_id' => $caseId, 'arc_queue_id' => $queueIds ] )
			->caller( __METHOD__ )
			->fetchRow();

		return $row ? $this->newCaseFromRow( $row ) : null;
	}

	/**
	 * Returns the cases of the queue in the given state, newest first. In the flagged edits queue,
	 * returns only the cases with enough flags of the given types.
	 *
	 * @param AbuseReviewAccountQueue $queue
	 * @param AbuseReviewCaseState $state
	 * @param string[] $flags The flag tags to count. Not used for the other queues.
	 * @param int $limit
	 * @param AbuseReviewCaseOffset|null $offset
	 * @return AbuseReviewCase[]
	 */
	public function getCases(
		AbuseReviewAccountQueue $queue,
		AbuseReviewCaseState $state,
		array $flags,
		int $limit,
		?AbuseReviewCaseOffset $offset
	): array {
		if ( $queue === AbuseReviewAccountQueue::FLAGGED_EDITS ) {
			if ( !$flags ) {
				return [];
			}

			return $this->fetchCases( $queue, $limit, state: $state, offset: $offset, flags: $flags );
		}

		return $this->fetchCases( $queue, $limit, state: $state, offset: $offset );
	}

	/**
	 * Returns the IndexPager query info for the cases of the queue in the given state, limited to the given actors,
	 * without the limit and offset. In the flagged edits queue, selects only the cases with enough
	 * flags of the given types.
	 *
	 * @param AbuseReviewAccountQueue $queue
	 * @param AbuseReviewCaseState $state
	 * @param string[] $flags The flag tags to count. Must not be empty for the flagged edits queue.
	 *   Not used for the other queues.
	 * @param int[] $actorIds Only the cases of these actors; empty for the cases of every actor
	 */
	public function getCaseQueryInfo(
		AbuseReviewAccountQueue $queue,
		AbuseReviewCaseState $state,
		array $flags,
		array $actorIds
	): array {
		$dbr = $this->dbProvider->getReplicaDatabase( self::VIRTUAL_DB_DOMAIN );

		$queryInfo = [
			'tables' => 'abuse_review_case',
			'fields' => self::CASE_FIELDS,
			'conds' => [
				'arc_queue_id' => $queue->getId(),
				...$this->newStateConditions( $dbr, $state ),
			],
		];
		if ( $queue === AbuseReviewAccountQueue::FLAGGED_EDITS ) {
			$queryInfo['conds'][] = $this->newFlagThresholdCondition( $dbr, $flags );
		}
		if ( $actorIds ) {
			$queryInfo['conds']['arc_actor'] = $actorIds;
		}

		return $queryInfo;
	}

	/**
	 * Returns the actor IDs of the user names that have an actor, matching the names exactly.
	 *
	 * @param string[] $usernames
	 * @return int[]
	 */
	public function getActorIdsOfUsernames( array $usernames ): array {
		if ( !$usernames ) {
			return [];
		}

		$result = $this->dbProvider->getReplicaDatabase()->newSelectQueryBuilder()
			->select( 'actor_id' )
			->from( 'actor' )
			->where( [ 'actor_name' => $usernames ] )
			->caller( __METHOD__ )
			->fetchFieldValues();

		$actorIds = [];
		foreach ( $result as $actorId ) {
			$actorIds[] = (int)$actorId;
		}

		return $actorIds;
	}

	/**
	 * Returns the cases of the queue that match the given filters, newest first.
	 *
	 * @return AbuseReviewCase[]
	 */
	private function fetchCases(
		AbuseReviewAccountQueue $queue,
		int $limit,
		?int $actorId = null,
		?AbuseReviewCaseState $state = null,
		?AbuseReviewCaseOffset $offset = null,
		?array $flags = null
	): array {
		$dbr = $this->dbProvider->getReplicaDatabase( self::VIRTUAL_DB_DOMAIN );
		$queryBuilder = $dbr->newSelectQueryBuilder()
			->select( self::CASE_FIELDS )
			->from( 'abuse_review_case' )
			->where( [ 'arc_queue_id' => $queue->getId() ] )
			->orderBy( [ 'arc_updated_timestamp', 'arc_id' ], SelectQueryBuilder::SORT_DESC )
			->limit( $limit )
			->caller( __METHOD__ );
		if ( $actorId !== null ) {
			$queryBuilder->andWhere( [ 'arc_actor' => $actorId ] );
		}
		if ( $state !== null ) {
			$queryBuilder->andWhere( $this->newStateConditions( $dbr, $state ) );
		}
		if ( $offset !== null ) {
			$queryBuilder->andWhere( $dbr->buildComparison( '<=', [
				'arc_updated_timestamp' => $dbr->timestamp( $offset->updatedTimestamp ),
				'arc_id' => $offset->id,
			] ) );
		}
		if ( $flags !== null ) {
			$queryBuilder->andWhere( $this->newFlagThresholdCondition( $dbr, $flags ) );
		}

		$cases = [];
		foreach ( $queryBuilder->fetchResultSet() as $row ) {
			$cases[] = $this->newCaseFromRow( $row );
		}

		return $cases;
	}

	/**
	 * Returns the conditions that a case is in the given state.
	 */
	private function newStateConditions( IReadableDatabase $dbr, AbuseReviewCaseState $state ): array {
		$conditions = [ 'arc_state' => $state->value ];
		if ( $state === AbuseReviewCaseState::HANDLED ) {
			// A case that a block or lock closed has no reviewer.
			$conditions[] = $dbr->expr( 'arc_handled_by_actor', '!=', 0 );
		}

		return $conditions;
	}

	/**
	 * Returns the condition that the counts of the given flags reach the threshold.
	 *
	 * @param IReadableDatabase $dbr
	 * @param string[] $flags
	 */
	private function newFlagThresholdCondition( IReadableDatabase $dbr, array $flags ): IExpression {
		$countPropertyNames = [];
		foreach ( $flags as $flag ) {
			$countPropertyNames[] = FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . $flag;
		}
		// A correlated subquery keeps the index order, so the query stops at the limit.
		$flagCountSumSql = $dbr->newSelectQueryBuilder()
			->select( 'SUM(arcp_value)' )
			->from( 'abuse_review_case_property' )
			->where( 'arcp_case_id = arc_id' )
			->andWhere( [ 'arcp_name' => $countPropertyNames ] )
			->caller( __METHOD__ )
			->getSQL();

		return new RawSQLExpression(
			'(' . $flagCountSumSql . ') >= ' . FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD
		);
	}

	/** Returns the case of a row with the fields that getCaseQueryInfo() selects. */
	public function newCaseFromRow( stdClass $row ): AbuseReviewCase {
		return new AbuseReviewCase(
			(int)$row->arc_id,
			(int)$row->arc_actor,
			AbuseReviewCaseState::from( (int)$row->arc_state ),
			ConvertibleTimestamp::convert( TimestampFormat::MW, $row->arc_updated_timestamp ),
			(int)$row->arc_handled_by_actor,
			AbuseReviewAccountQueue::fromId( (int)$row->arc_queue_id )
		);
	}

	/**
	 * Returns the properties of the case, or an empty array if the case has no properties.
	 *
	 * @return array<string,int> The value of each property, keyed by property name
	 */
	public function getCaseProperties( int $caseId ): array {
		return $this->getPropertiesOfCases( [ $caseId ] )[$caseId] ?? [];
	}

	/**
	 * Returns the properties of each case. A case without properties has no entry.
	 *
	 * @param int[] $caseIds
	 * @return array<int,array<string,int>> The value of each property, keyed by case ID and property name
	 */
	public function getPropertiesOfCases( array $caseIds ): array {
		if ( !$caseIds ) {
			return [];
		}

		$result = $this->dbProvider->getReplicaDatabase( self::VIRTUAL_DB_DOMAIN )->newSelectQueryBuilder()
			->select( [ 'arcp_case_id', 'arcp_name', 'arcp_value' ] )
			->from( 'abuse_review_case_property' )
			->where( [ 'arcp_case_id' => $caseIds ] )
			->caller( __METHOD__ )
			->fetchResultSet();

		$properties = [];
		foreach ( $result as $row ) {
			$properties[(int)$row->arcp_case_id][$row->arcp_name] = (int)$row->arcp_value;
		}

		return $properties;
	}
}
