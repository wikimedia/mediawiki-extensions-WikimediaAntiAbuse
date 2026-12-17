<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration\Special\Pager;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueueFilters;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\FlaggedAccountCaseProperties;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseManager;
use MediaWiki\Extension\WikimediaAntiAbuse\Special\Pager\FlaggedAccountsPager;
use MediaWiki\Output\OutputPage;
use MediaWiki\Permissions\Authority;
use MediaWiki\Request\FauxRequest;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Tests\Unit\HtmlAssertionHelperTrait;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use Psr\Log\NullLogger;
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\DOM\Document;
use Wikimedia\Parsoid\Ext\DOMUtils;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Special\Pager\FlaggedAccountsPager
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Special\Pager\AbuseReviewPager
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueueFilters
 * @group Database
 */
class FlaggedAccountsPagerTest extends MediaWikiIntegrationTestCase {
	use HtmlAssertionHelperTrait;
	use MockAuthorityTrait;

	private const AbuseReviewAccountQueue QUEUE = AbuseReviewAccountQueue::FLAGGED_EDITS;
	private const array VANDALISM_FLAGS = [
		FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . ChangeTagsHandler::VANDALISM_TAG =>
			FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD,
	];

	private AbuseReviewAccountCaseLookup $caseLookup;
	private AbuseReviewAccountCaseManager $caseManager;
	private IConnectionProvider $dbProvider;
	private OutputPage $outputPage;
	private Authority $viewer;

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValue( 'WikimediaAntiAbuseEnableVandalismTag', true );
		$services = $this->getServiceContainer();
		$this->caseLookup = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseLookup' );
		$this->caseManager = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseManager' );
		$this->dbProvider = $services->getConnectionProvider();
		$services->getActorNormalization()->acquireActorId(
			UserIdentityValue::newExternal( 'imported', 'Offset' ),
			$this->getDb()
		);
		$this->viewer = $this->mockRegisteredAuthorityWithPermissions( [ 'abusereview-vandalism-alpha-tester' ] );
	}

	public function testListsOpenCasesNewestFirst(): void {
		$this->overrideConfigValue( 'WikimediaAntiAbuseEnablePersonalInfoTag', true );
		$this->openCase(
			'20261104000000',
			[
				FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . ChangeTagsHandler::PERSONAL_INFO_TAG =>
					FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD,
			]
		);
		$newest = $this->openCase( '20261103000000' );
		$handled = $this->openCase( '20261102000000' );
		$oldest = $this->openCase( '20261101000000' );
		$this->caseManager->closeCase( $this->caseLookup->getCase( $handled, self::QUEUE ) );
		$page = $this->renderPage( [], $this->viewer );

		$this->assertSame(
			[
				$this->caseLookup->getCase( $newest, self::QUEUE )->id => $newest->getName(),
				$this->caseLookup->getCase( $oldest, self::QUEUE )->id => $oldest->getName(),
			],
			$this->getShownAccounts( $page ),
			'The open cases are listed newest first, each row with its case ID'
		);
		$this->assertNull( DOMCompat::querySelector( $page, 'details' ), 'The rows do not expand' );
		$this->assertSame(
			'{"updated":"20261103000000","isNoFurtherAction":false,"attributionHtml":null}',
			DOMCompat::getAttribute(
				$this->assertSelectorMatchesOneElementInNode(
					$page,
					'tbody tr:first-child .cdx-table-pager__col--flags '
						. '.mw-wikimediaantiabuse-abuse-review-case-verdicts-app'
				),
				'data-verdicts'
			),
			'The flags cell of a row holds the verdicts mount point with the update time of its case'
		);
	}

	public function testSkipsHiddenAccounts(): void {
		$this->openCase( '20261101000000' );
		$older = $this->openCase( '20261102000000' );
		$newer = $this->openCase( '20261103000000' );
		$blocked = $this->openCase( '20261104000000' );
		$this->getServiceContainer()->getDatabaseBlockStore()->insertBlockWithParams( [
			'targetUser' => $blocked,
			'by' => $this->getTestSysop()->getUser(),
		] );

		$firstPage = $this->renderPage( [ 'limit' => 1 ], $this->viewer );
		$firstOutput = $this->outputPage;
		$nextLink = DOMCompat::querySelector( $firstPage, 'a[rel="next"][href]' );
		$this->assertNotNull( $nextLink, 'The first page links to the next page' );
		$secondPage = $this->renderPage(
			wfCgiToArray( parse_url( DOMCompat::getAttribute( $nextLink, 'href' ), PHP_URL_QUERY ) ),
			$this->viewer
		);

		$this->assertSame(
			[ $this->caseLookup->getCase( $newer, self::QUEUE )->id => $newer->getName() ],
			$this->getShownAccounts( $firstPage ),
			'The first page skips the blocked account'
		);
		$this->assertSame(
			[ $this->caseLookup->getCase( $older, self::QUEUE )->id => $older->getName() ],
			$this->getShownAccounts( $secondPage ),
			'The next page starts right after the shown account'
		);
		$this->assertNull(
			DOMCompat::querySelector( DOMUtils::parseHTML( $firstOutput->getHTML() ), '.cdx-message--warning' ),
			'A page that skips a hidden account has no read limit warning'
		);
	}

	public function testWarnsWhenTheReadLimitIsReached(): void {
		$this->openCase( '20261101000000' );
		$this->openBlockedCases( 20 );

		$page = $this->renderPage( [ 'limit' => 1 ], $this->viewer );

		$this->assertSame( [], $this->getShownAccounts( $page ), 'Ten reads of blocked accounts show no account' );
		$this->assertSame(
			'(wikimediaantiabuse-special-abuse-review-flagged-accounts-read-limit-warning)',
			$this->assertSelectorMatchesOneElementInNode(
				DOMUtils::parseHTML( $this->outputPage->getHTML() ),
				'.cdx-message--warning'
			)->textContent,
			'The page warns that it stopped at the read limit'
		);
		$this->assertNull(
			DOMCompat::querySelector( $page, '.cdx-table__table__empty-state' ),
			'The page that hit the read limit has no empty state'
		);
	}

	public function testUsernameFilterReadsPastHiddenCases(): void {
		$shown = $this->openCase( '20261101000000' );
		$usernames = [ ...$this->openBlockedCases( 20 ), $shown->getName() ];

		$page = $this->renderPage( [ 'limit' => 1 ], $this->viewer, new AbuseReviewAccountQueueFilters( $usernames ) );

		$this->assertSame(
			[ $shown->getName() ],
			array_values( $this->getShownAccounts( $page ) ),
			'The hidden cases of the other names do not use up the reads before the shown case'
		);
		$this->assertNull(
			DOMCompat::querySelector( DOMUtils::parseHTML( $this->outputPage->getHTML() ), '.cdx-message--warning' ),
			'A username filter never shows the read limit warning'
		);
	}

	public function testNoWarningFromThePreviousLinkCheck(): void {
		$shown = $this->openCase( '20261101000000' );
		$blockStore = $this->getServiceContainer()->getDatabaseBlockStore();
		for ( $i = 0; $i < 10; $i++ ) {
			$account = $this->openCase( '20261102000000' );
			$blockStore->insertBlockWithParams( [
				'targetUser' => $account,
				'by' => $this->getTestSysop()->getUser(),
			] );
		}

		$page = $this->renderPage( [ 'offset' => $this->getDb()->timestamp( '20261102000000' ) ], $this->viewer );

		$this->assertSame(
			[ $this->caseLookup->getCase( $shown, self::QUEUE )->id => $shown->getName() ],
			$this->getShownAccounts( $page ),
			'The page lists the account below the offset'
		);
		$this->assertNull(
			DOMCompat::querySelector( DOMUtils::parseHTML( $this->outputPage->getHTML() ), '.cdx-message--warning' ),
			'Ten blocked accounts above the offset do not trigger the read limit warning'
		);
	}

	public function testPreviousLinksPastManyHiddenAccounts(): void {
		$this->openCase( '20261103000000' );
		$this->openBlockedCases( 51 );
		$this->openCase( '20261101000000' );

		$page = $this->renderPage( [ 'offset' => $this->getDb()->timestamp( '20261102000000' ) ], $this->viewer );

		$this->assertNotNull(
			DOMCompat::querySelector( $page, 'a[rel="prev"][href]' ),
			'The page links to the previous page past the blocked accounts'
		);
		$this->assertNotNull(
			DOMCompat::querySelector( $page, 'a[rel="first"][href]' ),
			'The page links to the first page past the blocked accounts'
		);
	}

	public function testShowsViewableFlagCounts(): void {
		$this->overrideConfigValue( 'WikimediaAntiAbuseEnablePersonalInfoTag', true );
		$this->openCase( '20261101000000', self::VANDALISM_FLAGS + [
			FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . ChangeTagsHandler::PERSONAL_INFO_TAG => 2,
		] );
		$chip = '(wikimediaantiabuse-special-abuse-review-flag-count: '
			. '(wikimediaantiabuse-special-abuse-review-flag-chip-mw-private-%s), %d)';

		$this->assertSame(
			[ sprintf( $chip, 'vandalism', FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD ) ],
			$this->getFlagChips( [ 'abusereview-vandalism-alpha-tester' ] ),
			'The vandalism viewer sees only the vandalism count'
		);
		$this->assertSame(
			[
				sprintf( $chip, 'vandalism', FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD ),
				sprintf( $chip, 'personal-info', 2 ),
			],
			$this->getFlagChips( [ 'abusereview-vandalism-alpha-tester', 'viewsuppressed' ] ),
			'The suppressor sees both counts, largest first'
		);
	}

	public function testFiltersByUsername(): void {
		$older = $this->openCase( '20261101000000' );
		$this->openCase( '20261102000000' );
		$newer = $this->openCase( '20261103000000' );

		$page = $this->renderPage(
			[],
			$this->viewer,
			new AbuseReviewAccountQueueFilters( [ $older->getName(), $newer->getName() ] )
		);
		$this->assertSame(
			[
				$this->caseLookup->getCase( $newer, self::QUEUE )->id => $newer->getName(),
				$this->caseLookup->getCase( $older, self::QUEUE )->id => $older->getName(),
			],
			$this->getShownAccounts( $page ),
			'The username filter keeps only the cases of the named accounts'
		);
		$page = $this->renderPage( [], $this->viewer, new AbuseReviewAccountQueueFilters( [ 'Unknown account' ] ) );
		$this->assertSame( [], $this->getShownAccounts( $page ), 'A filter by names without an actor shows no rows' );
	}

	public function testListsReviewedCasesWhenAsked(): void {
		$open = $this->openCase( '20261101000000' );
		$reviewed = $this->openCase( '20261102000000' );
		$reviewer = $this->getTestUser()->getUserIdentity();
		ConvertibleTimestamp::setFakeTime( '20261105000000' );
		$this->caseManager->markCaseNoFurtherAction(
			$this->caseLookup->getCase( $reviewed, self::QUEUE ),
			$reviewer
		);
		$closed = $this->openCase( '20261103000000' );
		$this->caseManager->closeCase( $this->caseLookup->getCase( $closed, self::QUEUE ) );
		$defaultPage = $this->renderPage( [], $this->viewer );

		$this->assertSame(
			[ $open->getName() ],
			array_values( $this->getShownAccounts( $defaultPage ) ),
			'By default the page lists only the open cases'
		);
		$page = $this->renderPage(
			[],
			$this->viewer,
			new AbuseReviewAccountQueueFilters( includeReviewedCases: true )
		);
		$this->assertSame(
			[ $reviewed->getName(), $open->getName() ],
			array_values( $this->getShownAccounts( $page ) ),
			'Including reviewed cases adds the case a reviewer handled, not the case a block closed'
		);
		$verdicts = json_decode( DOMCompat::getAttribute(
			$this->assertSelectorMatchesOneElementInNode( $page, 'tbody tr:first-child [data-verdicts]' ),
			'data-verdicts'
		), true );
		$this->assertArrayContains(
			[ 'updated' => '20261105000000', 'isNoFurtherAction' => true ],
			$verdicts,
			'The row of a reviewed case says that it needs no further action'
		);
		$reviewerName = $reviewer->getName();
		$this->assertSame(
			"(wikimediaantiabuse-special-abuse-review-verdict-attribution: $reviewerName, $reviewerName)",
			DOMCompat::getBody( DOMUtils::parseHTML( $verdicts['attributionHtml'] ) )->textContent,
			'The row of a reviewed case names the reviewer who handled it'
		);
	}

	public function testNamesWhoSentACaseBackForReview(): void {
		$account = $this->openCase( '20261101000000' );
		$sender = $this->getTestUser()->getUserIdentity();
		$this->caseManager->markCaseNoFurtherAction( $this->caseLookup->getCase( $account, self::QUEUE ), $sender );
		$this->caseManager->unmarkCaseNoFurtherAction( $this->caseLookup->getCase( $account, self::QUEUE ), $sender );

		$verdicts = json_decode( DOMCompat::getAttribute(
			$this->assertSelectorMatchesOneElementInNode( $this->renderPage( [], $this->viewer ), '[data-verdicts]' ),
			'data-verdicts'
		), true );
		$senderName = $sender->getName();
		$this->assertSame(
			"(wikimediaantiabuse-special-abuse-review-verdict-returned-attribution: $senderName, $senderName)",
			DOMCompat::getBody( DOMUtils::parseHTML( $verdicts['attributionHtml'] ) )->textContent,
			'The row of a case sent back for review names who sent it back'
		);
	}

	public function testPagesThroughOpenAndReviewedCasesInOrder(): void {
		$reviewer = $this->getTestUser()->getUserIdentity();
		$names = [];
		foreach ( [ '20261101', '20261102', '20261103', '20261104', '20261105' ] as $i => $day ) {
			$account = $this->openCase( $day . '000000' );
			if ( $i % 2 === 0 ) {
				ConvertibleTimestamp::setFakeTime( $day . '120000' );
				$this->caseManager->markCaseNoFurtherAction(
					$this->caseLookup->getCase( $account, self::QUEUE ),
					$reviewer
				);
			}
			array_unshift( $names, $account->getName() );
		}
		$filters = new AbuseReviewAccountQueueFilters( includeReviewedCases: true );

		$query = [ 'limit' => 2 ];
		$pages = [];
		for ( $i = 0; $i < 3; $i++ ) {
			$page = $this->renderPage( $query, $this->viewer, $filters );
			$pages[] = array_values( $this->getShownAccounts( $page ) );
			$query = $this->getLinkQuery( $page, 'next' ) ?? [];
		}

		$this->assertSame(
			$names,
			array_merge( ...$pages ),
			'The pages list the open and reviewed cases newest first, each once'
		);
		$this->assertSame( [], $query, 'The last page has no next link' );
		$this->assertSame(
			$pages[1],
			array_values( $this->getShownAccounts(
				$this->renderPage( $this->getLinkQuery( $page, 'prev' ), $this->viewer, $filters )
			) ),
			'The previous link of the last page leads to the second page'
		);
	}

	public function testEmptyForViewerWithoutFlags(): void {
		$this->assertSame(
			'(wikimediaantiabuse-special-abuse-review-flagged-accounts-empty-title)',
			$this->assertSelectorMatchesOneElementInNode(
				// A viewer without flags cannot see the flagged edits queue.
				$this->renderPage( [], $this->mockRegisteredNullAuthority(), viewableQueues: [] ),
				'.cdx-table__table__empty-state strong'
			)->textContent
		);
	}

	private function openCase( string $timestamp, array $flags = self::VANDALISM_FLAGS ): UserIdentity {
		ConvertibleTimestamp::setFakeTime( $timestamp );
		$account = $this->getMutableTestUser()->getUserIdentity();
		$this->caseManager->openCase( $account, self::QUEUE, $flags );

		return $account;
	}

	/** @return string[] */
	private function openBlockedCases( int $count ): array {
		ConvertibleTimestamp::setFakeTime( '20261102000000' );
		$blockStore = $this->getServiceContainer()->getDatabaseBlockStore();
		$names = [];
		$dbw = $this->getDb();
		$dbw->startAtomic( __METHOD__ );
		for ( $i = 0; $i < $count; $i++ ) {
			$account = User::createNew( "Blocked account $i" );
			$this->caseManager->openCase( $account, self::QUEUE, self::VANDALISM_FLAGS );
			$blockStore->insertBlockWithParams( [
				'targetUser' => $account,
				'by' => $this->getTestSysop()->getUser(),
			] );
			$names[] = $account->getName();
		}
		$dbw->endAtomic( __METHOD__ );

		return $names;
	}

	private function renderPage(
		array $query,
		Authority $viewer,
		AbuseReviewAccountQueueFilters $filters = new AbuseReviewAccountQueueFilters(),
		array $viewableQueues = [ self::QUEUE ]
	): Document {
		$context = new RequestContext();
		$context->setRequest( new FauxRequest( $query ) );
		$context->setAuthority( $viewer );
		$context->setLanguage( 'qqx' );
		$context->setTitle( SpecialPage::getTitleFor( 'AbuseReview' ) );
		$this->outputPage = $context->getOutput();
		$services = $this->getServiceContainer();
		$pager = new FlaggedAccountsPager(
			$context,
			$services->getLinkRenderer(),
			$this->dbProvider,
			$services->getLinkBatchFactory(),
			$this->caseLookup,
			$services->get( 'WikimediaAntiAbuseAbuseReviewCaseUserLookup' ),
			$services->get( 'WikimediaAntiAbuseAbuseReviewEnabledTagsProvider' ),
			$services->get( 'WikimediaAntiAbuseAbuseReviewVerdictPerformerLookup' ),
			$services->get( 'WikimediaAntiAbuseAbuseReviewVerdictAttributionFormatter' ),
			new NullLogger(),
			$filters,
			$viewableQueues
		);

		return DOMUtils::parseHTML( $pager->getFullOutput()->getContentHolderText() );
	}

	/** Returns the query of the paging link with the given rel, or null if the page has no such link. */
	private function getLinkQuery( Document $page, string $rel ): ?array {
		$link = DOMCompat::querySelector( $page, "a[rel=\"$rel\"][href]" );
		if ( !$link ) {
			return null;
		}
		parse_str( (string)parse_url( DOMCompat::getAttribute( $link, 'href' ), PHP_URL_QUERY ), $query );

		return array_intersect_key( $query, array_flip( [ 'offset', 'dir', 'limit' ] ) );
	}

	/** @return array<int,string> */
	private function getShownAccounts( Document $page ): array {
		$accounts = [];
		foreach ( DOMCompat::querySelectorAll( $page, 'tbody tr[data-case-id]' ) as $row ) {
			$accounts[(int)DOMCompat::getAttribute( $row, 'data-case-id' )] =
				$this->assertSelectorMatchesOneElementInNode( $row, '.mw-userlink' )->textContent;
		}

		return $accounts;
	}

	/** @return string[] */
	private function getFlagChips( array $rights ): array {
		$page = $this->renderPage( [], $this->mockRegisteredAuthorityWithPermissions( $rights ) );
		$chips = [];
		foreach ( DOMCompat::querySelectorAll( $page, 'tbody .cdx-info-chip__text' ) as $chip ) {
			$chips[] = $chip->textContent;
		}

		return $chips;
	}
}
