<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration\Special;

use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\FlaggedAccountCaseProperties;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\IAbuseReviewInstrumentationClient;
use MediaWiki\Extension\WikimediaAntiAbuse\Special\FlaggedAccountsTab;
use MediaWiki\Interwiki\ClassicInterwikiLookup;
use MediaWiki\MainConfigNames;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\RevisionRecord;
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\DOM\Element;
use Wikimedia\Parsoid\Ext\DOMUtils;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Special\SpecialAbuseReview
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Special\FlaggedAccountsTab
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Special\Pager\AbuseReviewPager
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Special\Pager\FlaggedEditsPager
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewQueueLookup
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewQueueFilters
 * @group Database
 */
class SpecialAbuseReviewTest extends SpecialAbuseReviewTestBase {

	private const string PERSONAL_INFO_TAG = 'mw-private-personal-info';

	/** @dataProvider provideQueueViewers */
	public function testUserCanExecute(
		bool $personalInfoTagEnabled,
		bool $vandalismTagEnabled,
		bool $linkSpamTagEnabled,
		array $rights,
		bool $expected
	): void {
		$this->overrideConfigValues( [
			'WikimediaAntiAbuseEnablePersonalInfoTag' => $personalInfoTagEnabled,
			'WikimediaAntiAbuseEnableVandalismTag' => $vandalismTagEnabled,
			'WikimediaAntiAbuseEnableLinkSpamTag' => $linkSpamTagEnabled,
		] );
		$this->setGroupPermissions( [ 'abuse-review-viewer' => array_fill_keys( $rights, true ) ] );

		$this->assertSame(
			$expected,
			$this->newSpecialPage()->userCanExecute(
				$this->getTestUser( [ 'abuse-review-viewer' ] )->getUser()
			)
		);
	}

	public static function provideQueueViewers(): array {
		return [
			'holds a right over the enabled personal information tag' => [
				'personalInfoTagEnabled' => true,
				'vandalismTagEnabled' => false,
				'linkSpamTagEnabled' => false,
				'rights' => [ 'viewsuppressed' ],
				'expected' => true,
			],
			'holds the other right over the enabled personal information tag' => [
				'personalInfoTagEnabled' => true,
				'vandalismTagEnabled' => false,
				'linkSpamTagEnabled' => false,
				'rights' => [ 'suppressrevision' ],
				'expected' => true,
			],
			'holds a right over the enabled vandalism tag' => [
				'personalInfoTagEnabled' => false,
				'vandalismTagEnabled' => true,
				'linkSpamTagEnabled' => false,
				'rights' => [ 'abusereview-vandalism-alpha-tester' ],
				'expected' => true,
			],
			'holds a right over the enabled link spam tag' => [
				'personalInfoTagEnabled' => false,
				'vandalismTagEnabled' => false,
				'linkSpamTagEnabled' => true,
				'rights' => [ 'abusereview-vandalism-alpha-tester' ],
				'expected' => true,
			],
			'holds a right over the disabled tag only' => [
				'personalInfoTagEnabled' => true,
				'vandalismTagEnabled' => false,
				'linkSpamTagEnabled' => false,
				'rights' => [ 'abusereview-vandalism-alpha-tester' ],
				'expected' => false,
			],
			'holds every right while no tag is enabled' => [
				'personalInfoTagEnabled' => false,
				'vandalismTagEnabled' => false,
				'linkSpamTagEnabled' => false,
				'rights' => [ 'viewsuppressed', 'suppressrevision', 'abusereview-vandalism-alpha-tester' ],
				'expected' => false,
			],
			'holds none of the rights' => [
				'personalInfoTagEnabled' => true,
				'vandalismTagEnabled' => true,
				'linkSpamTagEnabled' => false,
				'rights' => [],
				'expected' => false,
			],
		];
	}

	public function testUserBlockedSitewideCannotExecute(): void {
		$this->overrideConfigValues( [
			'WikimediaAntiAbuseEnablePersonalInfoTag' => true,
			'WikimediaAntiAbuseEnableVandalismTag' => true,
			'WikimediaAntiAbuseEnableLinkSpamTag' => true,
		] );
		$rights = [ 'viewsuppressed', 'suppressrevision', 'abusereview-vandalism-alpha-tester' ];
		$this->setGroupPermissions( [ 'abuse-review-viewer' => array_fill_keys( $rights, true ) ] );
		$user = $this->getTestUser( [ 'abuse-review-viewer' ] )->getUser();
		$this->getServiceContainer()->getDatabaseBlockStore()->insertBlockWithParams( [
			'targetUser' => $user,
			'by' => $this->getTestSysop()->getUser(),
			'expiry' => 'infinity',
			'sitewide' => true
		] );

		$this->assertFalse( $this->newSpecialPage()->userCanExecute( $user ) );
	}

	public function testViewWhenCannotSeeAnyAbuseTag(): void {
		$this->expectException( ErrorPageError::class );
		$this->expectExceptionMessage( 'You do not have any of the permissions needed to view this page' );
		$this->executeSpecialPage();
	}

	public function testViewWhenNoRevisionsPresent(): void {
		$testUser = $this->getTestUser( [ 'suppress' ] )->getUser();
		[ $html ] = $this->executeSpecialPage( '', null, null, $testUser );

		$htmlAsNode = DOMUtils::parseHTML( $html );
		$specialPageSummaryHtml = $this->assertSelectorMatchesOneElementInNode(
			$htmlAsNode,
			'.mw-specialpage-summary',
			true
		);
		$this->assertStringContainsString(
			'(wikimediaantiabuse-special-abuse-review-summary)',
			$specialPageSummaryHtml
		);

		$this->verifyFilterButtonPresent( $htmlAsNode, 0 );

		$tablePagerHtml = $this->commonVerifyTablePager( $htmlAsNode, false );
		$tablePagerEmptyContentHtml = $this->assertSelectorMatchesOneElement(
			$tablePagerHtml,
			'.cdx-table__table__empty-state-content'
		);
		foreach ( [ 'title', 'description', 'hint' ] as $part ) {
			$this->assertStringContainsString(
				"(wikimediaantiabuse-special-abuse-review-empty-$part)",
				$tablePagerEmptyContentHtml
			);
		}
		$this->assertSelectorMatchesOneElement(
			$tablePagerHtml,
			'.mw-wikimediaantiabuse-abuse-review-empty-mark'
		);

		$this->assertCount(
			0,
			DOMCompat::querySelectorAll( $htmlAsNode, '.cdx-table-pager' ),
			'an empty queue has nothing to page through'
		);
	}

	/** @dataProvider provideLinkSpamTabAlphaTestWarning */
	public function testLinkSpamTabAlphaTestWarning( bool $inAlphaTest ): void {
		$this->overrideConfigValues( [
			'WikimediaAntiAbuseEnableLinkSpamTag' => true,
			'WikimediaAntiAbuseLinkSpamTagInAlphaTest' => $inAlphaTest,
		] );
		$this->setGroupPermissions(
			[ 'link-spam-reviewer' => [ 'abusereview-vandalism-alpha-tester' => true ] ]
		);
		$testUser = $this->getTestUser( [ 'link-spam-reviewer' ] )->getUser();

		[ $html ] = $this->executeSpecialPage(
			'',
			new FauxRequest( [ 'tab' => ChangeTagsHandler::LINK_SPAM_TAG ] ),
			null,
			$testUser
		);

		$warning = DOMCompat::querySelector(
			DOMUtils::parseHTML( $html ),
			'.mw-wikimediaantiabuse-abuse-review-tab-summary-alpha-test-warning'
		);
		if ( !$inAlphaTest ) {
			$this->assertNull( $warning );
			return;
		}
		$this->assertNotNull( $warning );
		$this->assertStringContainsString(
			'(wikimediaantiabuse-special-abuse-review-tab-summary-alpha-test-warning-mw-private-link-spam)',
			DOMCompat::getInnerHTML( $warning )
		);
	}

	public static function provideLinkSpamTabAlphaTestWarning(): array {
		return [
			'In alpha test' => [ 'inAlphaTest' => true ],
			'Out of alpha test' => [ 'inAlphaTest' => false ],
		];
	}

	/**
	 * An edit that changed no lines still gets its link out to the full diff, the preview
	 * having nothing to show.
	 */
	public function testViewWhenRevisionHasNoContentChange(): void {
		$editStatus = $this->editPage( $this->getNonexistingTestPage(), '' );
		$this->assertStatusGood( $editStatus );
		$this->getServiceContainer()->getChangeTagsStore()->addTags(
			[ 'mw-private-personal-info' ],
			null,
			$editStatus->getNewRevision()->getId()
		);

		[ $html ] = $this->executeSpecialPage(
			'', null, null, $this->getTestUser( [ 'suppress' ] )->getUser()
		);
		$row = $this->assertSelectorMatchesOneElementInNode(
			DOMUtils::parseHTML( $html ),
			'.mw-wikimediaantiabuse-abuse-review-row'
		);

		$this->assertSelectorMatchesOneElementInNode(
			$row,
			'.mw-changeslist-links'
		);
		$this->assertNull(
			DOMCompat::querySelector( $row, '.mw-wikimediaantiabuse-abuse-review-row__diff' ),
			'a preview with no lines either side is left out rather than drawn empty'
		);
	}

	public function testViewWhenUsernameFilterSet(): void {
		$firstTestUser = $this->getTestUser()->getUser();
		$firstEditStatus = $this->editPage(
			$this->getNonexistingTestPage(),
			'test content',
			performer: $firstTestUser
		);
		$this->assertStatusGood( $firstEditStatus );
		$this->getServiceContainer()->getChangeTagsStore()->addTags(
			[ 'mw-private-personal-info' ],
			null,
			$firstEditStatus->getNewRevision()->getId()
		);

		$secondTestUser = $this->getTestSysop()->getUser();
		$secondEditStatus = $this->editPage(
			$this->getNonexistingTestPage(),
			'test content',
			performer: $secondTestUser
		);
		$this->assertStatusGood( $secondEditStatus );
		$this->getServiceContainer()->getChangeTagsStore()->addTags(
			[ 'mw-private-personal-info' ],
			null,
			$secondEditStatus->getNewRevision()->getId()
		);

		$context = RequestContext::getMain();
		$client = $this->createMock( IAbuseReviewInstrumentationClient::class );
		$client->expects( $this->once() )
			->method( 'submitInteraction' )
			->with(
				$context,
				'page_load',
				[
					'is_paging_results' => false,
					'pager_limit' => 123,
					'applied_filters' => [
						'show_false_positives' => false,
						'show_handled_revisions' => false,
						'username' => [ $firstTestUser->getName() ],
						'revision' => [],
						'page' => [],
						'tab' => 'mw-private-personal-info',
					],
				]
			);
		$this->setService( 'WikimediaAntiAbuseAbuseReviewInstrumentationClient', $client );

		$context->setRequest( new FauxRequest( [
			'username' => [ $firstTestUser->getName() ],
			'limit' => 123,
		] ) );
		$context->setUser( $this->getTestUser( [ 'suppress' ] )->getUser() );
		$context->setLanguage( 'qqx' );
		[ $html ] = $this->executeSpecialPage( '', null, null, null, false, $context );

		$this->assertArrayEquals(
			[
				'showFalsePositives' => false,
				'showHandledRevisions' => false,
				'showRecentEdits' => false,
				'recentEditsDelayMinutes' => 0,
				'username' => [ $firstTestUser->getName() ],
				'page' => [],
				'revision' => [],
				'tab' => '',
			],
			$context->getOutput()->getJsConfigVars()['wgWikimediaAntiAbuseActiveFilters'],
			false,
			true
		);

		$htmlAsNode = DOMUtils::parseHTML( $html );
		$this->verifyFilterButtonPresent( $htmlAsNode, 1 );

		$reviewRows = DOMCompat::querySelectorAll( $htmlAsNode, self::ROW_SELECTOR );
		$this->assertCount(
			1,
			$reviewRows,
			'Username filter should have filtered out the revision performed by the second user'
		);
		$this->assertSame(
			$firstEditStatus->getNewRevision()->getId(),
			(int)DOMCompat::getAttribute( $reviewRows[0], 'data-rev-id' ),
			'The visible row should be one performed by the first user'
		);
	}

	/** @dataProvider providePageFilter */
	public function testPageFilter( bool $useInterwikiPrefix, array $expectedPageFilter, int $expectedRows ): void {
		$this->overrideConfigValue(
			MainConfigNames::InterwikiCache,
			ClassicInterwikiLookup::buildCdbHash( [ [
				'iw_prefix' => 'en',
				'iw_url' => 'https://en.wikipedia.org/wiki/$1',
				'iw_api' => '',
				'iw_wikiid' => 'enwiki',
				'iw_local' => 0,
			] ] )
		);
		$titles = [];
		foreach ( [ 'First', 'Second' ] as $name ) {
			$page = $this->getNonexistingTestPage( "SpecialAbuseReviewTest $name" );
			$status = $this->editPage( $page, 'test content' );
			$this->assertStatusGood( $status );
			$this->getServiceContainer()->getChangeTagsStore()->addTags(
				[ self::PERSONAL_INFO_TAG ],
				null,
				$status->getNewRevision()->getId()
			);
			$titles[] = $page->getTitle()->getPrefixedText();
		}

		$context = RequestContext::getMain();
		$context->setRequest( new FauxRequest( [
			'page' => [ ( $useInterwikiPrefix ? 'en:' : '' ) . $titles[0] ],
		] ) );
		$context->setUser( $this->getTestUser( [ 'suppress' ] )->getUser() );
		$context->setLanguage( 'qqx' );
		[ $html ] = $this->executeSpecialPage( '', null, null, null, false, $context );

		$this->assertSame(
			array_map( static fn ( int $i ): string => $titles[$i], $expectedPageFilter ),
			$context->getOutput()->getJsConfigVars()['wgWikimediaAntiAbuseActiveFilters']['page']
		);
		$htmlAsNode = DOMUtils::parseHTML( $html );
		$this->verifyFilterButtonPresent( $htmlAsNode, count( $expectedPageFilter ) );
		$this->assertCount( $expectedRows, DOMCompat::querySelectorAll( $htmlAsNode, self::ROW_SELECTOR ) );
	}

	public static function providePageFilter(): array {
		return [
			'Local title' => [ 'useInterwikiPrefix' => false, 'expectedPageFilter' => [ 0 ], 'expectedRows' => 1 ],
			'Interwiki title' => [ 'useInterwikiPrefix' => true, 'expectedPageFilter' => [], 'expectedRows' => 2 ],
		];
	}

	/** @dataProvider provideUsernameFilterWhenUsernameIsHidden */
	public function testUsernameFilterWhenUsernameIsHidden(
		array $rights,
		int $usernameBits,
		bool $pageDeleted,
		bool $expectRow
	): void {
		$this->overrideConfigValues( [
			'WikimediaAntiAbuseEnableVandalismTag' => true,
			'WikimediaAntiAbuseAbuseReviewDelayMinutes' => [],
		] );
		$this->setGroupPermissions( [
			'abuse-review-test' => array_fill_keys( [ 'abusereview-vandalism-alpha-tester', ...$rights ], true ),
		] );

		$page = $this->getNonexistingTestPage();
		$editStatus = $this->editPage( $page, 'Vandalism content' );
		$this->assertStatusGood( $editStatus );
		$revision = $editStatus->getNewRevision();
		$revId = $revision->getId();
		$this->getServiceContainer()->getChangeTagsStore()->addTags( [ 'mw-private-vandalism' ], rev_id: $revId );
		$this->revisionDelete( $revId, [ $usernameBits => 1 ] );
		if ( $pageDeleted ) {
			$this->deletePage( $page );
		}

		[ $html ] = $this->executeSpecialPage(
			request: new FauxRequest( [
				'tab' => 'mw-private-vandalism',
				// The vandalism queue shows the rows of deleted pages only with the handled revisions.
				'wpShowHandledRevisions' => '1',
				'username' => [ $revision->getUser()->getName() ],
			] ),
			performer: $this->getTestUser( [ 'abuse-review-test' ] )->getUser()
		);

		$this->assertSame(
			$expectRow,
			DOMCompat::querySelector(
				DOMUtils::parseHTML( $html ),
				self::ROW_SELECTOR . '[data-rev-id="' . $revId . '"]'
			) !== null,
			'A row matches the username filter only when the viewer can see the username of its revision'
		);
	}

	public static function provideUsernameFilterWhenUsernameIsHidden(): array {
		$hidden = RevisionRecord::DELETED_USER;
		$suppressed = RevisionRecord::DELETED_USER | RevisionRecord::DELETED_RESTRICTED;

		return [
			'Viewer without deletedhistory, hidden username' => [
				'rights' => [],
				'usernameBits' => $hidden,
				'pageDeleted' => false,
				'expectRow' => false,
			],
			'Viewer without deletedhistory, suppressed username' => [
				'rights' => [],
				'usernameBits' => $suppressed,
				'pageDeleted' => false,
				'expectRow' => false,
			],
			'Viewer with deletedhistory, hidden username' => [
				'rights' => [ 'deletedhistory' ],
				'usernameBits' => $hidden,
				'pageDeleted' => false,
				'expectRow' => true,
			],
			'Viewer with deletedhistory, suppressed username' => [
				'rights' => [ 'deletedhistory' ],
				'usernameBits' => $suppressed,
				'pageDeleted' => false,
				'expectRow' => false,
			],
			'Viewer with deletedhistory and suppressrevision, suppressed username' => [
				'rights' => [ 'deletedhistory', 'suppressrevision' ],
				'usernameBits' => $suppressed,
				'pageDeleted' => false,
				'expectRow' => true,
			],
			'Viewer with deletedhistory, deleted page, hidden username' => [
				'rights' => [ 'deletedhistory' ],
				'usernameBits' => $hidden,
				'pageDeleted' => true,
				'expectRow' => true,
			],
			'Viewer with deletedhistory, deleted page, suppressed username' => [
				'rights' => [ 'deletedhistory' ],
				'usernameBits' => $suppressed,
				'pageDeleted' => true,
				'expectRow' => false,
			],
		];
	}

	/** @dataProvider provideViewWhenReferrerSet */
	public function testViewWhenReferrerSet( string $referrerSetInRequest, ?string $expectedReferrer ): void {
		$context = RequestContext::getMain();
		$client = $this->createMock( IAbuseReviewInstrumentationClient::class );
		$expectedInteractionData = [
			'is_paging_results' => false,
			'pager_limit' => 1,
			'applied_filters' => [
				'show_false_positives' => false,
				'show_handled_revisions' => false,
				'username' => [],
				'revision' => [],
				'page' => [],
				'tab' => 'mw-private-personal-info',
			]
		];
		if ( $expectedReferrer !== null ) {
			$expectedInteractionData['referrer'] = $expectedReferrer;
		}
		$client->expects( $this->once() )
			->method( 'submitInteraction' )
			->with(
				$context,
				'page_load',
				$expectedInteractionData
			);
		$this->setService( 'WikimediaAntiAbuseAbuseReviewInstrumentationClient', $client );

		$context->setRequest( new FauxRequest( [
			'limit' => 1,
			'referrer' => $referrerSetInRequest,
		] ) );
		$context->setUser( $this->getTestUser( [ 'suppress' ] )->getUser() );
		$context->setLanguage( 'qqx' );
		$this->executeSpecialPage( '', null, null, null, false, $context );
	}

	public static function provideViewWhenReferrerSet(): array {
		return [
			'Referrer set in request as echo_notification' => [
				'referrerSetInRequest' => 'echo_notification',
				'expectedReferrer' => 'echo_notification',
			],
			'Referrer set in request as unrecognised referrer' => [
				'referrerSetInRequest' => 'unrecognised_referrer',
				'expectedReferrer' => null,
			],
			'Referrer not set in request' => [
				'referrerSetInRequest' => '',
				'expectedReferrer' => null,
			],
		];
	}

	public function testVerdictNamesTheReviewerWhoRecordedIt(): void {
		$reviewer = $this->getTestUser( [ 'suppress' ] )->getUser();
		$revId = $this->createFlaggedRevisionId();
		$this->assertStatusGood(
			$this->getServiceContainer()->get( 'WikimediaAntiAbuseAbuseReviewTagService' )
				->markFalsePositive( $reviewer, $revId, self::PERSONAL_INFO_TAG )
		);

		[ $html ] = $this->executeSpecialPage(
			'', new FauxRequest( [ 'wpShowFalsePositives' => '1' ] ), null, $reviewer
		);
		$row = $this->getRowForRevision( DOMUtils::parseHTML( $html ), $revId );

		$bylineHtml = $this->getBylineHtml( $row );
		$this->assertStringContainsString(
			'(wikimediaantiabuse-special-abuse-review-verdict-attribution: ' . $reviewer->getName(),
			$bylineHtml,
			'the byline carries the reviewer\'s name for the message to resolve GENDER from'
		);
		$this->assertStringContainsString(
			$reviewer->getName(),
			DOMCompat::getInnerHTML(
				$this->assertSelectorMatchesOneElementInNode( DOMUtils::parseHTML( $bylineHtml ), 'a.mw-userlink' )
			),
			'the reviewer is linked beside the verdict they recorded'
		);
	}

	public function testReturnToReviewNamesWhoSentTheRevisionBack(): void {
		$reviewer = $this->getTestUser( [ 'suppress' ] )->getUser();
		$revId = $this->createFlaggedRevisionId();
		$tagService = $this->getServiceContainer()->get( 'WikimediaAntiAbuseAbuseReviewTagService' );
		$this->assertStatusGood(
			$tagService->markNoFurtherAction( $reviewer, $revId, self::PERSONAL_INFO_TAG )
		);
		$this->assertStatusGood(
			$tagService->unmarkNoFurtherAction( $reviewer, $revId, self::PERSONAL_INFO_TAG )
		);

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest(), null, $reviewer );
		$row = $this->getRowForRevision( DOMUtils::parseHTML( $html ), $revId );

		$bylineHtml = $this->getBylineHtml( $row );
		$this->assertStringContainsString(
			'(wikimediaantiabuse-special-abuse-review-verdict-returned-attribution: '
				. $reviewer->getName(),
			$bylineHtml,
			'a revision back in the queue is bylined to whoever sent it back'
		);
	}

	public function testExecuteForAVerdictRecordedBeforeAttributionExisted(): void {
		$revId = $this->createFlaggedRevisionId(
			[ self::PERSONAL_INFO_TAG, ChangeTagsHandler::PERSONAL_INFO_NO_FURTHER_ACTION_TAG ]
		);

		[ $html ] = $this->executeSpecialPage(
			'',
			new FauxRequest( [ 'wpShowHandledRevisions' => '1' ] ),
			null,
			$this->getTestUser( [ 'suppress' ] )->getUser()
		);
		$row = $this->getRowForRevision( DOMUtils::parseHTML( $html ), $revId );

		$verdicts = $this->getVerdictsPayload( $row );
		$this->assertArrayHasKey( 'attributionHtml', $verdicts );
		$this->assertNull(
			$verdicts['attributionHtml'],
			'a verdict recorded before attribution existed names nobody'
		);
	}

	public function testEachRowNamesTheReviewerWhoJudgedIt(): void {
		$firstReviewer = $this->getMutableTestUser( [ 'suppress' ] )->getUser();
		$secondReviewer = $this->getMutableTestUser( [ 'suppress' ] )->getUser();
		$tagService = $this->getServiceContainer()->get( 'WikimediaAntiAbuseAbuseReviewTagService' );
		$falsePositiveRevId = $this->createFlaggedRevisionId();
		$noFurtherActionRevId = $this->createFlaggedRevisionId();

		$this->assertStatusGood( $tagService->markFalsePositive(
			$firstReviewer, $falsePositiveRevId, self::PERSONAL_INFO_TAG
		) );
		$this->assertStatusGood( $tagService->markNoFurtherAction(
			$secondReviewer, $noFurtherActionRevId, self::PERSONAL_INFO_TAG
		) );

		[ $html ] = $this->executeSpecialPage(
			'',
			new FauxRequest( [ 'wpShowFalsePositives' => '1', 'wpShowHandledRevisions' => '1' ] ),
			null,
			$this->getTestUser( [ 'suppress' ] )->getUser()
		);
		$document = DOMUtils::parseHTML( $html );

		$falsePositiveByline = $this->getBylineHtml(
			$this->getRowForRevision( $document, $falsePositiveRevId )
		);
		$this->assertStringContainsString(
			$firstReviewer->getName(),
			$falsePositiveByline,
			'each row names the reviewer who judged that revision'
		);
		$this->assertStringNotContainsString(
			$secondReviewer->getName(),
			$falsePositiveByline,
			'no row names a reviewer who judged another revision'
		);
		$this->assertStringContainsString(
			$secondReviewer->getName(),
			$this->getBylineHtml(
				$this->getRowForRevision( $document, $noFurtherActionRevId )
			),
			'a row holding the other verdict names the reviewer who recorded it'
		);
	}

	public function testVerdictAttributionOutranksAnEarlierReturnToReview(): void {
		// Keep both tags in use: dropping a tag's last use deletes its definition
		$this->createFlaggedRevisionId(
			[ self::PERSONAL_INFO_TAG, ChangeTagsHandler::PERSONAL_INFO_NO_FURTHER_ACTION_TAG ]
		);
		$revId = $this->createFlaggedRevisionId();
		$returningReviewer = $this->getTestUser( [ 'suppress' ] )->getUser();
		$judgingReviewer = $this->getMutableTestUser( [ 'suppress' ] )->getUser();
		$tagService = $this->getServiceContainer()->get( 'WikimediaAntiAbuseAbuseReviewTagService' );
		$this->assertStatusGood(
			$tagService->markNoFurtherAction( $returningReviewer, $revId, self::PERSONAL_INFO_TAG )
		);
		$this->assertStatusGood(
			$tagService->unmarkNoFurtherAction( $returningReviewer, $revId, self::PERSONAL_INFO_TAG )
		);
		$this->assertStatusGood(
			$tagService->markNoFurtherAction( $judgingReviewer, $revId, self::PERSONAL_INFO_TAG )
		);

		[ $html ] = $this->executeSpecialPage(
			'',
			new FauxRequest( [ 'wpShowHandledRevisions' => '1' ] ),
			null,
			$this->getTestUser( [ 'suppress' ] )->getUser()
		);
		$byline = $this->getBylineHtml(
			$this->getRowForRevision( DOMUtils::parseHTML( $html ), $revId )
		);

		$this->assertStringContainsString(
			'(wikimediaantiabuse-special-abuse-review-verdict-attribution: '
				. $judgingReviewer->getName(),
			$byline,
			'the row names the reviewer whose verdict it holds'
		);
		$this->assertStringNotContainsString(
			'wikimediaantiabuse-special-abuse-review-verdict-returned-attribution',
			$byline,
			'a row holding a verdict is not bylined as one returned to the queue'
		);
		$this->assertStringNotContainsString(
			$returningReviewer->getName(),
			$byline,
			'the reviewer who sent the earlier verdict back is no longer named'
		);
	}

	public function testFlaggedAccountsTabComesAfterTheEditTabs(): void {
		$this->overrideConfigValues( [
			'WikimediaAntiAbuseEnableVandalismTag' => false,
			'WikimediaAntiAbuseEnableLinkSpamTag' => true,
			'WikimediaAntiAbuseEnableFlaggedAccountsQueue' => true,
		] );
		$this->setGroupPermissions( [ 'abuse-review-viewer' => [
			'viewsuppressed' => true,
			'abusereview-vandalism-alpha-tester' => true,
			'block' => true,
			'deletedhistory' => true,
		] ] );
		$this->getServiceContainer()->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseManager' )->openCase(
			$this->getMutableTestUser()->getUserIdentity(),
			AbuseReviewAccountQueue::FLAGGED_EDITS,
			[
				FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . ChangeTagsHandler::LINK_SPAM_TAG =>
					FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD,
			]
		);

		[ $html ] = $this->executeSpecialPage(
			'',
			null,
			null,
			$this->getTestUser( [ 'abuse-review-viewer' ] )->getUser()
		);

		$tabs = [];
		foreach ( DOMCompat::querySelectorAll( DOMUtils::parseHTML( $html ), '.cdx-tabs__list__item' ) as $tab ) {
			$tabs[DOMCompat::getAttribute( $tab, 'class' )] =
				$this->assertSelectorMatchesOneElementInNode( $tab, '.cdx-info-chip__text' )->textContent;
		}
		$this->assertSame(
			[
				'cdx-tabs__list__item mw-wikimediaantiabuse-abuse-review-tab-mw-private-personal-info' => '0',
				'cdx-tabs__list__item mw-wikimediaantiabuse-abuse-review-tab-mw-private-link-spam' => '0',
				'cdx-tabs__list__item mw-wikimediaantiabuse-abuse-review-tab-mw-private-flagged-accounts' => '1',
			],
			$tabs,
			'A viewer with the block and deletedhistory rights gets the Flagged accounts tab, after the edit tabs, '
				. 'with the open cases as its badge'
		);
	}

	public function testFlaggedAccountsTabShowsPlusAtReadLimit(): void {
		$this->overrideConfigValue( 'WikimediaAntiAbuseEnableVandalismTag', false );
		$viewer = $this->getTestUser( [ 'suppress' ] )->getUser();
		$flaggedAccountsTab = $this->createMock( FlaggedAccountsTab::class );
		$flaggedAccountsTab->expects( $this->atLeastOnce() )
			->method( 'isVisible' )
			->with( $viewer )
			->willReturn( true );
		$flaggedAccountsTab->expects( $this->once() )
			->method( 'getCaseCount' )
			->with( $viewer, 100 )
			->willReturn( [ 7, true ] );
		$this->setService( 'WikimediaAntiAbuseFlaggedAccountsTab', $flaggedAccountsTab );

		[ $html ] = $this->executeSpecialPage( '', null, null, $viewer );

		$tabs = [];
		foreach ( DOMCompat::querySelectorAll( DOMUtils::parseHTML( $html ), '.cdx-tabs__list__item' ) as $tab ) {
			$tabs[DOMCompat::getAttribute( $tab, 'class' )] =
				$this->assertSelectorMatchesOneElementInNode( $tab, '.cdx-info-chip__text' )->textContent;
		}
		$this->assertSame(
			[
				'cdx-tabs__list__item mw-wikimediaantiabuse-abuse-review-tab-mw-private-personal-info' => '0',
				'cdx-tabs__list__item mw-wikimediaantiabuse-abuse-review-tab-mw-private-flagged-accounts' =>
					'(wikimediaantiabuse-special-abuse-review-tab-count-capped: 7)',
			],
			$tabs,
			'A count stopped at the read limit shows as "N+", the edit tab count as a plain number'
		);
	}

	public function testFlaggedAccountsTabShowsAccountsTable(): void {
		$this->overrideConfigValue( 'WikimediaAntiAbuseEnableFlaggedAccountsQueue', true );
		$this->setGroupPermissions( [ 'abuse-review-viewer' => [
			'viewsuppressed' => true,
			'block' => true,
			'deletedhistory' => true,
		] ] );
		$client = $this->createMock( IAbuseReviewInstrumentationClient::class );
		$client->expects( $this->once() )
			->method( 'submitInteraction' )
			->with( $this->anything(), 'page_load', [
				'is_paging_results' => false,
				'pager_limit' => 50,
				'applied_filters' => [
					'show_false_positives' => false,
					'show_handled_revisions' => false,
					'username' => [],
					'revision' => [],
					'page' => [],
					'tab' => FlaggedAccountsTab::TAB_ID,
				],
				'referrer' => 'echo_notification',
			] );
		$this->setService( 'WikimediaAntiAbuseAbuseReviewInstrumentationClient', $client );
		$this->getServiceContainer()->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseManager' )->openCase(
			$this->getMutableTestUser()->getUserIdentity(),
			AbuseReviewAccountQueue::FLAGGED_EDITS,
			[
				FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . self::PERSONAL_INFO_TAG =>
					FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD,
			]
		);

		$context = RequestContext::getMain();
		$context->setRequest( new FauxRequest( [
			'tab' => FlaggedAccountsTab::TAB_ID,
			'referrer' => 'echo_notification',
		] ) );
		$context->setUser( $this->getTestUser( [ 'abuse-review-viewer' ] )->getUser() );
		$context->setLanguage( 'qqx' );
		[ $html ] = $this->executeSpecialPage( context: $context );

		$this->assertArrayHasKey(
			'wgWikimediaAntiAbuseViewerBylines',
			$context->getOutput()->getJsConfigVars(),
			'The Flagged accounts tab gives the client the bylines of the viewer'
		);
		$document = DOMUtils::parseHTML( $html );
		$this->assertStringContainsString(
			'(wikimediaantiabuse-special-abuse-review-summary-with-accounts)',
			$this->assertSelectorMatchesOneElementInNode( $document, '.mw-specialpage-summary', true ),
			'A viewer of the Flagged accounts tab gets the page intro about edits and accounts'
		);
		$this->assertStringContainsString(
			'(wikimediaantiabuse-special-abuse-review-tab-summary-mw-private-flagged-accounts)',
			$this->assertSelectorMatchesOneElementInNode(
				$document,
				'.mw-wikimediaantiabuse-abuse-review-tab-summary',
				true
			),
			'The page shows the summary of the Flagged accounts tab'
		);
		$this->assertSelectorMatchesOneElementInNode(
			$this->assertSelectorMatchesOneElementInNode( $document, '.mw-wikimediaantiabuse-abuse-review-table' ),
			self::ROW_SELECTOR
		);
		$this->assertNotNull(
			DOMCompat::querySelector( $document, '#mw-wikimediaantiabuse-abuse-review-filter-app' ),
			'The Flagged accounts tab has the filters'
		);
		$this->verifyFilterButtonPresent( $document, 0 );
	}

	public function testFlaggedAccountsTabFiltersByUsername(): void {
		$this->overrideConfigValue( 'WikimediaAntiAbuseEnableFlaggedAccountsQueue', true );
		$this->setGroupPermissions( [ 'abuse-review-viewer' => [
			'viewsuppressed' => true,
			'block' => true,
			'deletedhistory' => true,
		] ] );
		$caseManager = $this->getServiceContainer()->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseManager' );
		$queue = AbuseReviewAccountQueue::FLAGGED_EDITS;
		$flags = [
			FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . self::PERSONAL_INFO_TAG =>
				FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD,
		];
		$account = $this->getMutableTestUser()->getUserIdentity();
		$caseManager->openCase( $account, $queue, $flags );
		$caseManager->openCase( $this->getMutableTestUser()->getUserIdentity(), $queue, $flags );

		[ $html ] = $this->executeSpecialPage(
			'',
			new FauxRequest( [ 'tab' => FlaggedAccountsTab::TAB_ID, 'username' => [ $account->getName() ] ] ),
			null,
			$this->getTestUser( [ 'abuse-review-viewer' ] )->getUser()
		);

		$document = DOMUtils::parseHTML( $html );
		$this->verifyFilterButtonPresent( $document, 1 );
		$this->assertSelectorMatchesOneElementInNode( $document, self::ROW_SELECTOR );
	}

	public function testFlaggedAccountsTabIncludesHandledAccounts(): void {
		$this->overrideConfigValue( 'WikimediaAntiAbuseEnableFlaggedAccountsQueue', true );
		$this->setGroupPermissions( [ 'abuse-review-viewer' => [
			'viewsuppressed' => true,
			'block' => true,
			'deletedhistory' => true,
		] ] );
		$services = $this->getServiceContainer();
		$caseManager = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseManager' );
		$queue = AbuseReviewAccountQueue::FLAGGED_EDITS;
		$flags = [
			FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . self::PERSONAL_INFO_TAG =>
				FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD,
		];
		$account = $this->getMutableTestUser()->getUserIdentity();
		$caseManager->openCase( $account, $queue, $flags );
		$caseManager->markCaseNoFurtherAction(
			$services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseLookup' )->getCase( $account, $queue ),
			$this->getTestUser()->getUserIdentity()
		);

		[ $html ] = $this->executeSpecialPage(
			'',
			new FauxRequest( [ 'tab' => FlaggedAccountsTab::TAB_ID, 'wpShowHandledRevisions' => 1 ] ),
			null,
			$this->getTestUser( [ 'abuse-review-viewer' ] )->getUser()
		);

		$document = DOMUtils::parseHTML( $html );
		$this->verifyFilterButtonPresent( $document, 1 );
		$this->assertSelectorMatchesOneElementInNode( $document, self::ROW_SELECTOR );
	}

	private function getBylineHtml( Element $row ): string {
		$bylineHtml = $this->getVerdictsPayload( $row )['attributionHtml'];
		$this->assertIsString( $bylineHtml, 'the row hands the client a byline naming who last acted on its flag' );

		return $bylineHtml;
	}

}
