<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Special\Pager;

use InvalidArgumentException;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueueFilters;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseState;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewCaseUserLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewEnabledTagsProvider;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictAttributionFormatter;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictPerformerLookup;
use MediaWiki\Html\Html;
use MediaWiki\Linker\Linker;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\User\UserIdentity;
use Psr\Log\LoggerInterface;
use stdClass;
use Wikimedia\Rdbms\FakeResultWrapper;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IResultWrapper;

class FlaggedAccountsPager extends AbuseReviewPager {

	private const string TARGET_FIELD = 'target';
	private const string FLAGS_FIELD = 'flags';
	private const string TIMESTAMP_FIELD = 'timestamp';
	private const int PREV_NEXT_LINK_CHECK_BATCH_SIZE = 50;

	/** @var string[] */
	private readonly array $viewableFlags;

	/** @var AbuseReviewAccountQueue[] The queues whose cases the pager reads */
	private readonly array $shownQueues;

	/** @var int[] */
	private readonly array $actorIds;

	/** @var array<int,UserIdentity> */
	private array $usersByActorId = [];

	/** @var array<int,array<string,int>> */
	private array $flagCountsByCaseId = [];

	/** @var array<int,UserIdentity> */
	private array $reviewersByCaseId = [];

	private bool $readLimitReached = false;

	/** The queue of the cases that getQueryInfo() selects */
	private AbuseReviewAccountQueue $queryQueue = AbuseReviewAccountQueue::FLAGGED_EDITS;

	/** The state of the cases that getQueryInfo() selects */
	private AbuseReviewCaseState $queryState = AbuseReviewCaseState::OPEN;

	/**
	 * @param IContextSource $context
	 * @param LinkRenderer $linkRenderer
	 * @param IConnectionProvider $dbProvider
	 * @param LinkBatchFactory $linkBatchFactory
	 * @param AbuseReviewAccountCaseLookup $caseLookup
	 * @param AbuseReviewCaseUserLookup $caseUserLookup
	 * @param AbuseReviewEnabledTagsProvider $enabledTagsProvider
	 * @param AbuseReviewVerdictPerformerLookup $verdictPerformerLookup
	 * @param AbuseReviewVerdictAttributionFormatter $verdictAttributionFormatter
	 * @param LoggerInterface $logger
	 * @param AbuseReviewAccountQueueFilters $filters
	 * @param AbuseReviewAccountQueue[] $viewableQueues The account queues that the viewer can see
	 */
	public function __construct(
		IContextSource $context,
		LinkRenderer $linkRenderer,
		IConnectionProvider $dbProvider,
		private readonly LinkBatchFactory $linkBatchFactory,
		private readonly AbuseReviewAccountCaseLookup $caseLookup,
		private readonly AbuseReviewCaseUserLookup $caseUserLookup,
		AbuseReviewEnabledTagsProvider $enabledTagsProvider,
		private readonly AbuseReviewVerdictPerformerLookup $verdictPerformerLookup,
		private readonly AbuseReviewVerdictAttributionFormatter $verdictAttributionFormatter,
		private readonly LoggerInterface $logger,
		private readonly AbuseReviewAccountQueueFilters $filters,
		array $viewableQueues,
	) {
		$this->mDb = $dbProvider->getReplicaDatabase( AbuseReviewAccountCaseLookup::VIRTUAL_DB_DOMAIN );
		parent::__construct(
			$context->msg( 'wikimediaantiabuse-special-abuse-review-flagged-accounts-caption' )->text(),
			$context,
			$linkRenderer,
			count( $filters->usernames ) + (int)$filters->includeReviewedCases
		);
		$this->viewableFlags = $enabledTagsProvider->getViewableReviewableTags( $context->getAuthority() );
		$this->shownQueues = $viewableQueues;
		$this->actorIds = $caseLookup->getActorIdsOfUsernames( $filters->usernames );
	}

	/** @inheritDoc */
	protected function getFieldNames(): array {
		return [
			self::TARGET_FIELD =>
				$this->msg( 'wikimediaantiabuse-special-abuse-review-flagged-accounts-heading-account' )->text(),
			self::FLAGS_FIELD =>
				$this->msg( 'wikimediaantiabuse-special-abuse-review-flagged-accounts-heading-flags' )->text(),
			self::TIMESTAMP_FIELD =>
				$this->msg( 'wikimediaantiabuse-special-abuse-review-flagged-accounts-heading-timestamp' )->text(),
		];
	}

	/** @inheritDoc */
	protected function getEmptyStateMessageKeys(): array {
		return [
			'title' => 'wikimediaantiabuse-special-abuse-review-flagged-accounts-empty-title',
			'description' => 'wikimediaantiabuse-special-abuse-review-flagged-accounts-empty-description',
			'hint' => 'wikimediaantiabuse-special-abuse-review-flagged-accounts-empty-hint',
		];
	}

	/** @inheritDoc */
	public function formatValue( $name, $value ): string {
		$row = $this->mCurrentRow;
		$user = $this->usersByActorId[(int)$row->arc_actor];

		return match ( $name ) {
			self::TARGET_FIELD => $this->getLinkRenderer()->makeUserLink( $user, $this->getContext() )
				. Linker::userToolLinks( $user->getId(), $user->getName() ),
			self::FLAGS_FIELD => $this->buildFlags( $this->caseLookup->newCaseFromRow( $row ) ),
			self::TIMESTAMP_FIELD => htmlspecialchars(
				$this->getLanguage()->userTimeAndDate( $row->arc_updated_timestamp, $this->getUser() )
			),
			default => throw new InvalidArgumentException( "Unable to format $name" ),
		};
	}

	private function buildFlags( AbuseReviewCase $case ): string {
		$flagCounts = $this->flagCountsByCaseId[$case->id];
		arsort( $flagCounts );
		$chips = '';
		foreach ( $flagCounts as $flag => $count ) {
			$chips .= $this->buildFlagChip( $flag, $count );
		}
		$isNoFurtherAction = $case->state === AbuseReviewCaseState::HANDLED;
		$reviewer = $this->reviewersByCaseId[$case->id] ?? null;
		$attributionHtml = null;
		if ( $reviewer !== null ) {
			$attributionHtml = $this->verdictAttributionFormatter->format(
				$this->getContext(),
				$reviewer,
				$isNoFurtherAction
			);
		}
		// @phan-suppress-next-line SecurityCheck-DoubleEscaped
		$mountPoint = Html::element( 'span', [
			'class' => 'mw-wikimediaantiabuse-abuse-review-case-verdicts-app',
			'data-case-id' => $case->id,
			'data-verdicts' => json_encode( [
				'updated' => $case->updatedTimestamp,
				'isNoFurtherAction' => $isNoFurtherAction,
				'attributionHtml' => $attributionHtml,
			], JSON_THROW_ON_ERROR ),
		] );

		return Html::rawElement( 'span', [ 'class' => 'mw-wikimediaantiabuse-abuse-review-row__tags' ], $chips )
			. $mountPoint;
	}

	protected function buildRowContent( stdClass $row ): ?string {
		return null;
	}

	/** @inheritDoc */
	public function getQueryInfo(): array {
		return $this->caseLookup->getCaseQueryInfo(
			$this->queryQueue,
			$this->queryState,
			$this->viewableFlags,
			$this->actorIds
		);
	}

	/** @inheritDoc */
	public function reallyDoQuery( $offset, $limit, $order ): IResultWrapper {
		if ( !$this->shownQueues || ( $this->filters->usernames && !$this->actorIds ) ) {
			return new FakeResultWrapper( [] );
		}
		if ( $this->filters->usernames ) {
			// An account has at most one case in a queue, so one read gets all the cases of the names.
			$caseLimit = count( $this->actorIds ) * count( $this->shownQueues );
			$readRows = $this->readRows( $offset, max( $limit, $caseLimit ), $order );
			return new FakeResultWrapper( array_slice( $this->getShownRows( $readRows ), 0, $limit ) );
		}

		$readLimit = $limit;
		if ( $order !== $this->getQueryOrder() ) {
			$readLimit = max( $limit, self::PREV_NEXT_LINK_CHECK_BATCH_SIZE );
		}
		$readRows = $this->readRows( $offset, $readLimit, $order );
		$shownRows = $this->getShownRows( $readRows );
		$reads = 1;
		while (
			$reads < AbuseReviewCaseUserLookup::MAX_CASE_READS &&
			count( $shownRows ) < $limit &&
			$readRows->numRows() === $readLimit
		) {
			$readRows = $this->readRowsAfter( $readRows, $readLimit, $order );
			$shownRows = array_merge( $shownRows, $this->getShownRows( $readRows ) );
			$reads++;
		}
		if (
			$order === $this->getQueryOrder() &&
			$reads === AbuseReviewCaseUserLookup::MAX_CASE_READS &&
			count( $shownRows ) < $limit &&
			$readRows->numRows() === $readLimit
		) {
			$this->readLimitReached = true;
		}

		return new FakeResultWrapper( array_slice( $shownRows, 0, $limit ) );
	}

	/** Reads the rows after the last given row, with an exclusive offset also when isFirst() made it inclusive. */
	private function readRowsAfter( IResultWrapper $readRows, int $limit, bool $order ): IResultWrapper {
		$readRows->seek( $readRows->numRows() - 1 );
		$lastRow = $readRows->fetchObject();
		$includeOffset = $this->mIncludeOffset;
		$this->mIncludeOffset = false;
		try {
			return $this->readRows( "$lastRow->arc_updated_timestamp|$lastRow->arc_id", $limit, $order );
		} finally {
			$this->mIncludeOffset = $includeOffset;
		}
	}

	/**
	 * Reads the open cases of each shown queue, and the reviewed ones if the filters ask for them. Each queue and
	 * state has its own query, so that each uses the arc_queue_id_state_timestamp index for its order; one query for
	 * all of them sorts all their rows.
	 */
	private function readRows( string $offset, int $limit, bool $order ): IResultWrapper {
		$states = [ AbuseReviewCaseState::OPEN ];
		if ( $this->filters->includeReviewedCases ) {
			$states[] = AbuseReviewCaseState::HANDLED;
		}
		if ( count( $this->shownQueues ) === 1 && count( $states ) === 1 ) {
			$this->queryQueue = $this->shownQueues[0];

			return parent::reallyDoQuery( $offset, $limit, $order );
		}

		$rows = [];
		try {
			foreach ( $this->shownQueues as $queue ) {
				foreach ( $states as $state ) {
					$this->queryQueue = $queue;
					$this->queryState = $state;
					$rows = array_merge(
						$rows,
						iterator_to_array( parent::reallyDoQuery( $offset, $limit, $order ) )
					);
				}
			}
		} finally {
			$this->queryQueue = AbuseReviewAccountQueue::FLAGGED_EDITS;
			$this->queryState = AbuseReviewCaseState::OPEN;
		}
		usort( $rows, static fn ( stdClass $a, stdClass $b ): int =>
			[ $a->arc_updated_timestamp, (int)$a->arc_id ] <=> [ $b->arc_updated_timestamp, (int)$b->arc_id ]
		);
		if ( $order === self::QUERY_DESCENDING ) {
			$rows = array_reverse( $rows );
		}

		// Each query read up to $limit rows after the offset, so the first $limit rows of all are the next rows.
		return new FakeResultWrapper( array_slice( $rows, 0, $limit ) );
	}

	/** @return stdClass[] */
	private function getShownRows( IResultWrapper $readRows ): array {
		$cases = [];
		$rowsByCaseId = [];
		foreach ( $readRows as $row ) {
			$case = $this->caseLookup->newCaseFromRow( $row );
			$cases[] = $case;
			$rowsByCaseId[$case->id] = $row;
		}
		$shownCases = $this->caseUserLookup->getShownCases( $cases, $this->getAuthority() );
		$this->usersByActorId += $shownCases->usersByActorId;
		$this->flagCountsByCaseId += $shownCases->flagCountsByCaseId;

		$shownRows = [];
		foreach ( $shownCases->cases as $case ) {
			$shownRows[] = $rowsByCaseId[$case->id];
		}

		return $shownRows;
	}

	/** @inheritDoc */
	protected function getEmptyBody(): string {
		return $this->readLimitReached ? '' : parent::getEmptyBody();
	}

	/** @inheritDoc */
	protected function getHeader(): string {
		if ( $this->readLimitReached ) {
			$this->getOutput()->addHTML( Html::warningBox(
				$this->msg( 'wikimediaantiabuse-special-abuse-review-flagged-accounts-read-limit-warning' )->escaped()
			) );
			$this->logger->warning( 'Flagged accounts page hit the read limit', [ 'limit' => $this->mLimit ] );
		}

		return parent::getHeader();
	}

	/** @inheritDoc */
	protected function doBatchLookups(): void {
		parent::doBatchLookups();

		$linkBatch = $this->linkBatchFactory->newLinkBatch()->setCaller( __METHOD__ );
		$cases = [];
		foreach ( $this->mResult as $row ) {
			$linkBatch->addUser( $this->usersByActorId[(int)$row->arc_actor] );
			$cases[] = $this->caseLookup->newCaseFromRow( $row );
		}
		$this->reviewersByCaseId = $this->verdictPerformerLookup->lookUpCaseReviewers( $cases, $this->getAuthority() );
		foreach ( $this->reviewersByCaseId as $reviewer ) {
			$linkBatch->addUser( $reviewer );
		}
		$linkBatch->execute();
	}

	/** @inheritDoc */
	protected function getRowAttrs( $row ): array {
		return array_merge( parent::getRowAttrs( $row ), [ 'data-case-id' => $row->arc_id ] );
	}

	/** @inheritDoc */
	public function getIndexField(): array {
		return [ self::TIMESTAMP_FIELD => [ 'arc_updated_timestamp', 'arc_id' ] ];
	}

	/** @inheritDoc */
	public function getDefaultSort(): string {
		return self::TIMESTAMP_FIELD;
	}

	/** @inheritDoc */
	protected function isFieldSortable( $field ): bool {
		return $field === self::TIMESTAMP_FIELD;
	}
}
