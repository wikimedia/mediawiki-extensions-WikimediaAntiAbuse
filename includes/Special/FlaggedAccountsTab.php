<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Special;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueueFilters;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseOffset;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseState;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewCaseUserLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewEnabledTagsProvider;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictAttributionFormatter;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictPerformerLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Special\Pager\FlaggedAccountsPager;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Output\OutputPage;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Permissions\Authority;
use Psr\Log\LoggerInterface;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Gets information about the Flagged accounts tab of Special:AbuseReview, and adds the tab's table to the page.
 */
class FlaggedAccountsTab {

	/**
	 * The name of the tab in the tab parameter of the page.
	 */
	public const string TAB_ID = 'mw-private-flagged-accounts';

	public function __construct(
		private readonly AbuseReviewAccountCaseLookup $caseLookup,
		private readonly AbuseReviewCaseUserLookup $caseUserLookup,
		private readonly AbuseReviewEnabledTagsProvider $enabledTagsProvider,
		private readonly AbuseReviewVerdictPerformerLookup $verdictPerformerLookup,
		private readonly AbuseReviewVerdictAttributionFormatter $verdictAttributionFormatter,
		private readonly IConnectionProvider $dbProvider,
		private readonly LinkBatchFactory $linkBatchFactory,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Returns whether the user can see the queue.
	 */
	public function isVisible( Authority $authority ): bool {
		return $this->caseUserLookup->canViewQueue( $authority );
	}

	/**
	 * Returns the number of open cases the viewer sees in all the queues of the tab, up to the cap plus one, and
	 * whether the read limit stopped it.
	 *
	 * @return array{int,bool}
	 */
	public function getCaseCount( Authority $viewer, int $countCap ): array {
		$totalCount = 0;
		$isReadLimitReached = false;
		foreach ( $this->caseUserLookup->getViewableQueues( $viewer ) as $queue ) {
			[ $queueCount, $isQueueReadLimitReached ] = $this->getQueueCaseCount( $queue, $viewer, $countCap );
			$totalCount += $queueCount;
			$isReadLimitReached = $isReadLimitReached || $isQueueReadLimitReached;
			if ( $totalCount > $countCap ) {
				break;
			}
		}

		return [ min( $totalCount, $countCap + 1 ), $isReadLimitReached && $totalCount <= $countCap ];
	}

	/**
	 * Returns the number of open cases the viewer sees in the queue, up to the cap plus one, and whether the read
	 * limit stopped it.
	 *
	 * @return array{int,bool}
	 */
	private function getQueueCaseCount( AbuseReviewAccountQueue $queue, Authority $viewer, int $countCap ): array {
		$pageSize = $countCap + 1;
		$count = 0;
		$reads = 0;
		$offset = null;
		$hasMoreCases = true;
		$flags = $this->enabledTagsProvider->getViewableReviewableTags( $viewer );
		while ( $hasMoreCases && $count <= $countCap && $reads < AbuseReviewCaseUserLookup::MAX_CASE_READS ) {
			$cases = $this->caseLookup->getCases(
				$queue,
				AbuseReviewCaseState::OPEN,
				$flags,
				$pageSize,
				$offset
			);
			$reads++;
			$count += count( $this->caseUserLookup->getShownCases( $cases, $viewer )->cases );
			$hasMoreCases = count( $cases ) === $pageSize;
			if ( $hasMoreCases ) {
				$lastCase = $cases[$pageSize - 1];
				$offset = new AbuseReviewCaseOffset( $lastCase->updatedTimestamp, $lastCase->id - 1 );
			}
		}

		return [ min( $count, $countCap + 1 ), $hasMoreCases && $count <= $countCap ];
	}

	/**
	 * Adds the table of the cases that the viewer sees and that match the filters, and returns its pager.
	 */
	public function render(
		OutputPage $output,
		LinkRenderer $linkRenderer,
		AbuseReviewAccountQueueFilters $filters
	): FlaggedAccountsPager {
		$pager = new FlaggedAccountsPager(
			$output->getContext(),
			$linkRenderer,
			$this->dbProvider,
			$this->linkBatchFactory,
			$this->caseLookup,
			$this->caseUserLookup,
			$this->enabledTagsProvider,
			$this->verdictPerformerLookup,
			$this->verdictAttributionFormatter,
			$this->logger,
			$filters,
			$this->caseUserLookup->getViewableQueues( $output->getAuthority() )
		);
		$output->addParserOutputContent(
			$pager->getFullOutput(),
			ParserOptions::newFromContext( $output->getContext() )
		);

		return $pager;
	}
}
