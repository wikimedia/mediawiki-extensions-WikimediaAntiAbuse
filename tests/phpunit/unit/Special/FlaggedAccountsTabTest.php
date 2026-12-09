<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Unit\Special;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCaseState;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewShownCases;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewCaseUserLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewEnabledTagsProvider;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictAttributionFormatter;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewVerdictPerformerLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Special\FlaggedAccountsTab;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWikiUnitTestCase;
use Psr\Log\NullLogger;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Special\FlaggedAccountsTab
 */
class FlaggedAccountsTabTest extends MediaWikiUnitTestCase {

	use MockAuthorityTrait;

	private const AbuseReviewAccountQueue QUEUE = AbuseReviewAccountQueue::FLAGGED_EDITS;

	public function testGetCaseCountStopsAboveTheCap(): void {
		$viewer = $this->mockRegisteredNullAuthority();
		$flags = [ ChangeTagsHandler::VANDALISM_TAG ];
		$cases = [
			new AbuseReviewCase( 2, 20, AbuseReviewCaseState::OPEN, '20261102000000', 0 ),
			new AbuseReviewCase( 1, 10, AbuseReviewCaseState::OPEN, '20261101000000', 0 ),
		];
		$shownCases = new AbuseReviewShownCases( $cases, [], [] );
		$caseLookup = $this->createMock( AbuseReviewAccountCaseLookup::class );
		$caseLookup->expects( $this->once() )
			->method( 'getCases' )
			->with( self::QUEUE, AbuseReviewCaseState::OPEN, $flags, 2, null )
			->willReturn( $cases );
		$enabledTagsProvider = $this->createMock( AbuseReviewEnabledTagsProvider::class );
		$enabledTagsProvider->expects( $this->once() )
			->method( 'getViewableReviewableTags' )
			->with( $viewer )
			->willReturn( $flags );
		$caseUserLookup = $this->createMock( AbuseReviewCaseUserLookup::class );
		$caseUserLookup->method( 'getViewableQueues' )
			->with( $viewer )
			->willReturn( [ self::QUEUE ] );
		$caseUserLookup->expects( $this->once() )
			->method( 'getShownCases' )
			->with( $cases, $viewer )
			->willReturn( $shownCases );
		$flaggedAccountsTab = new FlaggedAccountsTab(
			$caseLookup,
			$caseUserLookup,
			$enabledTagsProvider,
			$this->createNoOpMock( AbuseReviewVerdictPerformerLookup::class ),
			$this->createNoOpMock( AbuseReviewVerdictAttributionFormatter::class ),
			$this->createNoOpMock( IConnectionProvider::class ),
			$this->createNoOpMock( LinkBatchFactory::class ),
			new NullLogger()
		);

		$this->assertSame(
			[ 2, false ],
			$flaggedAccountsTab->getCaseCount( $viewer, 1 ),
			'A first page with more shown open cases than the cap gives one more than the cap'
		);
	}
}
