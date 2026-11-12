<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Special;

use MediaWiki\ChangeTags\ChangeTagsStore;
use MediaWiki\CommentFormatter\RowCommentFormatter;
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueueFilters;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewQueueFilters;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewEnabledTagsProvider;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewQueueLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictAttributionFormatter;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictPerformerLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\IAbuseReviewInstrumentationClient;
use MediaWiki\Extension\WikimediaAntiAbuse\Special\Navigation\AbuseReviewTabsBuilder;
use MediaWiki\Extension\WikimediaAntiAbuse\Special\Pager\AbuseReviewPager;
use MediaWiki\Extension\WikimediaAntiAbuse\Special\Pager\FlaggedEditsPager;
use MediaWiki\Html\Html;
use MediaWiki\Message\Message;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Revision\RevisionStore;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\User;
use Wikimedia\Codex\Component\HtmlSnippet;
use Wikimedia\Codex\Localization\MediaWikiLocalization;
use Wikimedia\Codex\Utility\Codex;
use Wikimedia\Rdbms\IConnectionProvider;

class SpecialAbuseReview extends SpecialPage {

	/**
	 * @var string[] The list of valid referrers for Special:AbuseReview. If the referrer is not in this list,
	 *   it will be ignored for the purposes of instrumentation
	 */
	public const array VALID_REFERRERS = [ 'echo_notification' ];

	/** @var int The limit of rows to count when building the tabs or Echo banner */
	private const int ROW_COUNT_CAP = 100;

	private string $abuseReviewTag;
	private bool $includeFalsePositives;
	private bool $includeHandledRevisions;
	private array $usernamesFilter;
	private array $revisionsFilter;
	/** @var Title[] */
	private array $pagesFilter;
	private bool $includeRecentEdits;

	/** @var string[] The names of the queues the user may review, in tab order */
	private array $tabs;
	/** @var string The name of the queue that is shown */
	private string $selectedTab;

	/**
	 * @var int The number of filters applied (counting all filters present in the filters dialog)
	 */
	private int $numberOfFiltersApplied = 0;

	public function __construct(
		private readonly ChangeTagsStore $changeTagsStore,
		private readonly RevisionStore $revisionStore,
		private readonly LinkBatchFactory $linkBatchFactory,
		private readonly RowCommentFormatter $rowCommentFormatter,
		private readonly IAbuseReviewInstrumentationClient $instrumentationClient,
		private readonly TitleFactory $titleFactory,
		private readonly IConnectionProvider $dbProvider,
		private readonly AbuseReviewEnabledTagsProvider $abuseReviewEnabledTagsProvider,
		private readonly AbuseReviewVerdictPerformerLookup $verdictPerformerLookup,
		private readonly AbuseReviewVerdictAttributionFormatter $verdictAttributionFormatter,
		private readonly AbuseReviewQueueLookup $queueLookup,
		private readonly FlaggedAccountsTab $flaggedAccountsTab,
	) {
		parent::__construct( 'AbuseReview' );
	}

	/** @inheritDoc */
	public function execute( $subPage ): void {
		parent::execute( $subPage );
		$this->addHelpLink( 'Extension:WikimediaAntiAbuse' );
		$this->getOutput()->addModuleStyles( [
			'ext.wikimediaAntiAbuse.styles',
			'mediawiki.diff.styles',
			'mediawiki.interface.helpers.styles',
		] );
		$this->getOutput()->addModules( 'ext.wikimediaAntiAbuse' );

		$this->selectTab();
		$appliedFilters = $this->parseFilters();
		if ( $this->selectedTab === AbuseReviewAccountQueue::FLAGGED_ACCOUNTS->value ) {
			$this->getOutput()->addHTML( '<div id="mw-wikimediaantiabuse-abuse-review-filter-app"></div>' );
			$this->getOutput()->addHTML( $this->buildTabs() );
			$pager = $this->flaggedAccountsTab->render(
				$this->getOutput(),
				$this->getLinkRenderer(),
				new AbuseReviewAccountQueueFilters(
					$this->usernamesFilter,
					includeReviewedCases: $this->includeHandledRevisions
				)
			);
			$this->submitPageLoadInteraction( $pager, $appliedFilters );
			return;
		}

		$this->getOutput()->addJsConfigVars(
			'wgWikimediaAntiAbuseViewerBylines',
			[
				'recorded' => $this->verdictAttributionFormatter->format(
					$this->getContext(),
					$this->getUser(),
					true
				),
				'returned' => $this->verdictAttributionFormatter->format(
					$this->getContext(),
					$this->getUser(),
					false
				),
			]
		);
		$this->getOutput()->addHtml( '<div id="mw-wikimediaantiabuse-abuse-review-filter-app"></div>' );

		if ( $this->abuseReviewTag !== '' ) {
			$this->getOutput()->addJsConfigVars( 'wgWikimediaAntiAbuseRowStatus', [
				'queue' => $this->abuseReviewTag,
				'pollSeconds' => max( 0, (int)$this->getConfig()->get( 'WikimediaAntiAbuseAbuseReviewPollSeconds' ) ),
				'handledReasonMessages' => FlaggedEditsPager::HANDLED_REASON_MESSAGES,
			] );
		}

		$this->getOutput()->addHTML( $this->buildTabs() );
		$pager = $this->displayPager();
		$this->submitPageLoadInteraction( $pager, $appliedFilters );
	}

	private function selectTab(): void {
		$this->tabs = $this->abuseReviewEnabledTagsProvider->getViewableReviewableTags( $this->getAuthority() );
		if ( $this->flaggedAccountsTab->isVisible( $this->getAuthority() ) ) {
			$this->tabs[] = AbuseReviewAccountQueue::FLAGGED_ACCOUNTS->value;
		}

		$selectedTab = $this->getRequest()->getVal( 'tab', '' );
		if ( $selectedTab === '' ) {
			$this->selectedTab = $this->tabs[0] ?? '';
		} else {
			$this->selectedTab = in_array( $selectedTab, $this->tabs, true ) ? $selectedTab : '';
		}
	}

	/**
	 * Parse the filters from the request, returning the applied filters in a format acceptable by the
	 * instrumentation client. Also sets the class properties for the filters, which are used by the pager.
	 */
	private function parseFilters(): array {
		$selectedTabForFilters = $this->getRequest()->getVal( 'tab', '' ) === '' ? '' : $this->selectedTab;
		$this->abuseReviewTag = $this->selectedTab === '' ? '' : $this->selectedTab;

		$showFalsePositives = $this->getRequest()->getBool( 'wpShowFalsePositives' );
		$this->includeFalsePositives = $showFalsePositives;
		if ( $showFalsePositives ) {
			$this->numberOfFiltersApplied++;
		}

		$showHandledRevisions = $this->getRequest()->getBool( 'wpShowHandledRevisions' );
		$this->includeHandledRevisions = $showHandledRevisions;
		if ( $this->includeHandledRevisions ) {
			$this->numberOfFiltersApplied++;
		}

		$this->usernamesFilter = $this->getArrayParam( 'username' );
		if ( $this->usernamesFilter ) {
			$this->numberOfFiltersApplied += count( $this->usernamesFilter );
		}

		$this->revisionsFilter = array_values( array_filter( array_map(
			'intval',
			$this->getArrayParam( 'revision' )
		) ) );
		if ( $this->revisionsFilter ) {
			$this->numberOfFiltersApplied += count( $this->revisionsFilter );
		}

		$this->pagesFilter = array_values( array_filter(
			array_filter( array_map( $this->titleFactory->newFromText( ... ), $this->getArrayParam( 'page' ) ) ),
			// Only allow filtering by valid local titles
			static fn ( Title $title ): bool => !$title->isExternal()
		) );
		if ( $this->pagesFilter ) {
			$this->numberOfFiltersApplied += count( $this->pagesFilter );
		}

		$showRecentEdits = $this->getRequest()->getBool( 'showRecentEdits' );
		$configuredDelayMinutes = $this->queueLookup->getDelayMinutes( $this->abuseReviewTag );
		$this->includeRecentEdits = $showRecentEdits;
		if ( $showRecentEdits && $configuredDelayMinutes > 0 ) {
			$this->numberOfFiltersApplied++;
		}

		$pagersFilterAsStringArray = array_map(
			static fn ( Title $title ): string => $title->getPrefixedText(),
			$this->pagesFilter
		);
		$this->getOutput()->addJsConfigVars(
			'wgWikimediaAntiAbuseActiveFilters',
			[
				'showFalsePositives' => $showFalsePositives,
				'showHandledRevisions' => $showHandledRevisions,
				'showRecentEdits' => $showRecentEdits,
				'recentEditsDelayMinutes' => $configuredDelayMinutes,
				'username' => $this->usernamesFilter,
				'page' => $pagersFilterAsStringArray,
				'revision' => $this->revisionsFilter,
				'tab' => $selectedTabForFilters,
			]
		);

		$filtersForInstrumentation = [
			'show_false_positives' => $showFalsePositives,
			'show_handled_revisions' => $showHandledRevisions,
			'username' => $this->usernamesFilter,
			'revision' => $this->revisionsFilter,
			'page' => $pagersFilterAsStringArray,
			'tab' => $this->selectedTab,
		];
		if ( $configuredDelayMinutes > 0 ) {
			$filtersForInstrumentation['show_recent_edits'] = $showRecentEdits;
		}
		return $filtersForInstrumentation;
	}

	/**
	 * Given a parameter name that takes an array of values, return the array of values from the request
	 * after sanitising.
	 *
	 * @return string[]
	 */
	private function getArrayParam( string $paramName ): array {
		return array_values( array_filter(
			$this->getRequest()->getArray( $paramName, [] ),
			static fn ( $value ): bool => is_string( $value ) && $value !== ''
		) );
	}

	/**
	 * Displays the flagged edits pager, returning the instance of the pager for use in instrumentation.
	 */
	private function displayPager(): FlaggedEditsPager {
		// If user is viewing revisions from a notification, then show a banner linking them back to the main view
		if (
			$this->getRequest()->getVal( 'referrer' ) === 'echo_notification' &&
			$this->revisionsFilter &&
			$this->selectedTab === 'mw-private-personal-info'
		) {
			// Notifications only exist for revisions with the mw-private-personal-info tag,
			// so we can filter by that to get the count of other revisions to review
			$tagFilter = $this->changeTagsStore->filterViewableTags(
				[ 'mw-private-personal-info' ],
				$this->getAuthority()
			)[0] ?? '';
			if ( $tagFilter ) {
				$otherRevisionsToReviewCount = $this->getRowCount(
					new AbuseReviewQueueFilters( $tagFilter ),
					$this->revisionsFilter
				);
				if ( $otherRevisionsToReviewCount ) {
					$this->displayEchoNotificationBanner( $otherRevisionsToReviewCount );
				}
			}
		}

		$pager = $this->getPager(
			new AbuseReviewQueueFilters(
				$this->abuseReviewTag,
				includeFalsePositives: $this->includeFalsePositives,
				includeHandledRevisions: $this->includeHandledRevisions,
				includeRecentEdits: $this->includeRecentEdits,
				usernames: $this->usernamesFilter,
				revisionIds: $this->revisionsFilter,
				pages: $this->pagesFilter
			),
			$this->numberOfFiltersApplied
		);
		$this->getOutput()->addParserOutputContent(
			$pager->getFullOutput(),
			ParserOptions::newFromContext( $this->getContext() )
		);
		return $pager;
	}

	private function displayEchoNotificationBanner( int $otherRevisionsToReviewCount ): void {
		$bannerContentHtml = $this->msg( 'wikimediaantiabuse-special-abuse-review-echo-notification-banner' )
			->numParams( count( $this->revisionsFilter ), $otherRevisionsToReviewCount )
			->rawParams( $this->getLinkRenderer()->makeKnownLink(
				$this->getPageTitle(),
				$this->msg( 'wikimediaantiabuse-special-abuse-review-echo-notification-banner-link' )->text(),
				[],
				[ 'tab' => 'mw-private-personal-info' ]
			) )
			->parse();

		$bannerHtml = ( new Codex( new MediaWikiLocalization( $this->getContext() ) ) )
			->message()
			->setType( 'notice' )
			->setContent( new HtmlSnippet( $bannerContentHtml ) )
			->setAttributes( [ 'class' => 'mw-wikimediaantiabuse-abuse-review-echo-notification-banner' ] )
			->getHtml();
		$this->getOutput()->addHTML( $bannerHtml );
	}

	/**
	 * Fetches the number of rows over all pages for the provided queue filters, optionally excluding specific
	 * revisions from the count.
	 */
	private function getRowCount( AbuseReviewQueueFilters $queueFilters, array $excludeRevisions ): int {
		$rowCount = 0;
		$dbr = $this->dbProvider->getReplicaDatabase();
		$authority = $this->getAuthority();
		foreach ( $this->queueLookup->getTablesToQuery( $queueFilters, $authority ) as $table => $revIdField ) {
			$rowCountQueryBuilder = $dbr->newSelectQueryBuilder()
				->queryInfo( $this->queueLookup->getQueryInfo( $table, $queueFilters, $authority ) )
				->clearFields()
				->select( 'changetagdisplay.ct_id' );
			if ( $excludeRevisions ) {
				$rowCountQueryBuilder->where( $dbr->expr( $revIdField, '!=', $excludeRevisions ) );
			}
			$rowCount += $rowCountQueryBuilder
				->limit( self::ROW_COUNT_CAP + 1 )
				->caller( __METHOD__ )
				->fetchRowCount();
		}

		return $rowCount;
	}

	/**
	 * Constructs an instance of the {@link FlaggedEditsPager} with the provided filters applied.
	 */
	private function getPager( AbuseReviewQueueFilters $queueFilters, int $numberOfFiltersApplied ): FlaggedEditsPager {
		return new FlaggedEditsPager(
			$this->getContext(),
			$this->getLinkRenderer(),
			$this->queueLookup,
			$this->revisionStore,
			$this->linkBatchFactory,
			$this->rowCommentFormatter,
			$this->verdictPerformerLookup,
			$this->verdictAttributionFormatter,
			$queueFilters,
			$numberOfFiltersApplied
		);
	}

	private function submitPageLoadInteraction( AbuseReviewPager $pager, array $appliedFilters ): void {
		$pageLoadInstrumentationData = [
			'is_paging_results' => $pager->mOffset || $pager->mIsBackwards,
			'pager_limit' => $pager->mLimit,
			'applied_filters' => $appliedFilters,
		];
		$referrer = $this->getRequest()->getText( 'referrer' );
		if ( in_array( $referrer, self::VALID_REFERRERS, true ) ) {
			$pageLoadInstrumentationData['referrer'] = $referrer;
		}
		$this->instrumentationClient->submitInteraction(
			$this->getContext(),
			'page_load',
			$pageLoadInstrumentationData
		);
	}

	/**
	 * Builds the HTML for the tabs which allow the user to switch between the different abuse review queues.
	 */
	private function buildTabs(): string {
		[ $tabCounts, $tabsWithReadLimitReached ] = $this->getTabsWithCounts();
		$tabsBuilder = new AbuseReviewTabsBuilder(
			$this->getContext(),
			$tabCounts,
			$tabsWithReadLimitReached,
			$this->selectedTab,
			self::ROW_COUNT_CAP
		);

		$selectedTabSummary = '';
		if ( $this->selectedTab ) {
			if ( $this->isSelectedTabInAlphaTest() ) {
				// Uses:
				// * wikimediaantiabuse-special-abuse-review-tab-summary-alpha-test-warning-mw-private-vandalism
				// * wikimediaantiabuse-special-abuse-review-tab-summary-alpha-test-warning-mw-private-link-spam
				$selectedTabSummary .= ( new Codex( new MediaWikiLocalization( $this->getContext() ) ) )
					->message()
					->setType( 'warning' )
					->setAttributes( [
						'class' => 'mw-wikimediaantiabuse-abuse-review-tab-summary-alpha-test-warning',
					] )
					->setContent( $this->msg(
						'wikimediaantiabuse-special-abuse-review-tab-summary-alpha-test-warning-'
							. $this->selectedTab
					)->text() )
					->getHtml();
			}

			// Uses:
			// * wikimediaantiabuse-special-abuse-review-tab-summary-mw-private-personal-info
			// * wikimediaantiabuse-special-abuse-review-tab-summary-mw-private-vandalism
			// * wikimediaantiabuse-special-abuse-review-tab-summary-mw-private-vandalism-rollback
			// * wikimediaantiabuse-special-abuse-review-tab-summary-mw-private-link-spam
			// * wikimediaantiabuse-special-abuse-review-tab-summary-mw-private-link-spam-rollback
			// * wikimediaantiabuse-special-abuse-review-tab-summary-mw-private-flagged-accounts
			$selectedTabMsgKey = 'wikimediaantiabuse-special-abuse-review-tab-summary-' . $this->selectedTab;
			if (
				in_array( $this->selectedTab, [ 'mw-private-vandalism', 'mw-private-link-spam' ], true ) &&
				!$this->isSelectedTabInAlphaTest()
			) {
				$selectedTabMsgKey .= '-rollback';
			}
			$selectedTabSummaryHtml = $this->msg( $selectedTabMsgKey )->parseAsBlock();
			$delayMinutes = $this->queueLookup->getDelayMinutes( $this->selectedTab );
			if ( $delayMinutes > 0 ) {
				$selectedTabSummaryHtml .= $this->msg( 'wikimediaantiabuse-special-abuse-review-recent-edits-hidden' )
					->numParams( $delayMinutes )
					->parseAsBlock();
			}
			$selectedTabSummary .= Html::rawElement(
				'div',
				[ 'class' => 'mw-wikimediaantiabuse-abuse-review-tab-summary' ],
				$selectedTabSummaryHtml
			);
		}

		return $tabsBuilder->getHtml() . $selectedTabSummary;
	}

	private function isSelectedTabInAlphaTest(): bool {
		return match ( $this->selectedTab ) {
			'mw-private-vandalism' => (bool)$this->getConfig()->get( 'WikimediaAntiAbuseVandalismTagInAlphaTest' ),
			'mw-private-link-spam' => (bool)$this->getConfig()->get( 'WikimediaAntiAbuseLinkSpamTagInAlphaTest' ),
			default => false,
		};
	}

	/**
	 * Returns the row or account count of each tab, and the tabs whose count stopped at the read limit.
	 *
	 * @return array{array<string,int>,string[]}
	 */
	private function getTabsWithCounts(): array {
		if ( count( $this->tabs ) < 2 ) {
			return [ array_fill_keys( $this->tabs, 0 ), [] ];
		}

		$counts = [];
		$tabsWithReadLimitReached = [];
		foreach ( $this->tabs as $tab ) {
			if ( $tab !== AbuseReviewAccountQueue::FLAGGED_ACCOUNTS->value ) {
				$counts[$tab] = $this->getRowCount( new AbuseReviewQueueFilters( $tab ), [] );
				continue;
			}
			[ $counts[$tab], $isReadLimitReached ] = $this->flaggedAccountsTab->getCaseCount(
				$this->getAuthority(),
				self::ROW_COUNT_CAP
			);
			if ( $isReadLimitReached ) {
				$tabsWithReadLimitReached[] = $tab;
			}
		}

		return [ $counts, $tabsWithReadLimitReached ];
	}

	/** @inheritDoc */
	public function getDescription(): Message {
		return $this->msg( 'wikimediaantiabuse-special-abuse-review' );
	}

	/** @inheritDoc */
	protected function outputHeader( $summaryMessageKey = '' ): void {
		$pageSummaryMessageKey = $this->flaggedAccountsTab->isVisible( $this->getAuthority() )
			? 'wikimediaantiabuse-special-abuse-review-summary-with-accounts'
			: 'wikimediaantiabuse-special-abuse-review-summary';
		parent::outputHeader( $pageSummaryMessageKey );
	}

	/** @inheritDoc */
	protected function displayRestrictionError(): void {
		throw new ErrorPageError(
			'permissionserrors',
			'wikimediaantiabuse-special-abuse-review-permission-error'
		);
	}

	/** @inheritDoc */
	public function userCanExecute( User $user ): bool {
		return (bool)$this->changeTagsStore->filterViewableTags(
			$this->abuseReviewEnabledTagsProvider->getAllEnabledTags(),
			$user
		);
	}

	/**
	 * @inheritDoc
	 * @codeCoverageIgnore Merely declarative
	 */
	public function isRestricted() {
		return true;
	}

	/**
	 * @inheritDoc
	 * @codeCoverageIgnore Merely declarative
	 */
	protected function getGroupName(): string {
		return 'changes';
	}
}
