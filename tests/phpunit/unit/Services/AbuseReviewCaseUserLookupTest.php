<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Unit\Services;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountBlockLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewCaseUserLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewEnabledTagsProvider;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\UserIdentityLookup;
use MediaWikiUnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewCaseUserLookup
 */
class AbuseReviewCaseUserLookupTest extends MediaWikiUnitTestCase {

	use MockAuthorityTrait;

	private AbuseReviewEnabledTagsProvider&MockObject $enabledTagsProvider;

	protected function setUp(): void {
		parent::setUp();

		$this->enabledTagsProvider = $this->createMock( AbuseReviewEnabledTagsProvider::class );
	}

	/** @dataProvider provideViewers */
	public function testCanViewQueue(
		bool $isQueueEnabled,
		array $viewerRights,
		array $viewableFlags,
		int $expectedFlagReads,
		bool $expectedCanView
	): void {
		$viewer = $this->mockRegisteredAuthorityWithPermissions( $viewerRights );
		$this->enabledTagsProvider->expects( $this->exactly( 2 * $expectedFlagReads ) )
			->method( 'getViewableReviewableTags' )
			->with( $viewer )
			->willReturn( $viewableFlags );

		$caseUserLookup = new AbuseReviewCaseUserLookup(
			$isQueueEnabled ? [ AbuseReviewAccountQueue::FLAGGED_EDITS ] : [],
			$this->createNoOpMock( UserIdentityLookup::class ),
			$this->createNoOpMock( ActorNormalization::class ),
			$this->createNoOpMock( AbuseReviewAccountBlockLookup::class ),
			$this->createNoOpMock( AbuseReviewAccountCaseLookup::class ),
			$this->enabledTagsProvider
		);

		$this->assertSame(
			$expectedCanView,
			$caseUserLookup->canViewQueue( $viewer ),
			'The queue must be enabled, and the viewer needs the block and deletedhistory rights ' .
				'and an enabled flag that the viewer can see'
		);
		$this->assertSame(
			$expectedCanView ? [ AbuseReviewAccountQueue::FLAGGED_EDITS ] : [],
			$caseUserLookup->getViewableQueues( $viewer ),
			'The viewer can see the flagged edits queue only if the viewer can see the tab'
		);
	}

	public static function provideViewers(): array {
		return [
			'Viewer without the block right' => [
				'isQueueEnabled' => true,
				'viewerRights' => [ 'deletedhistory', 'abusereview-vandalism-alpha-tester' ],
				'viewableFlags' => [ ChangeTagsHandler::VANDALISM_TAG ],
				'expectedFlagReads' => 0,
				'expectedCanView' => false,
			],
			'Viewer with the block right but without the deletedhistory right' => [
				'isQueueEnabled' => true,
				'viewerRights' => [ 'block', 'abusereview-vandalism-alpha-tester' ],
				'viewableFlags' => [ ChangeTagsHandler::VANDALISM_TAG ],
				'expectedFlagReads' => 0,
				'expectedCanView' => false,
			],
			'Viewer with the block and deletedhistory rights who cannot see an enabled flag' => [
				'isQueueEnabled' => true,
				'viewerRights' => [ 'block', 'deletedhistory' ],
				'viewableFlags' => [],
				'expectedFlagReads' => 1,
				'expectedCanView' => false,
			],
			'Viewer with the block and deletedhistory rights who can see an enabled flag' => [
				'isQueueEnabled' => true,
				'viewerRights' => [ 'block', 'deletedhistory', 'abusereview-vandalism-alpha-tester' ],
				'viewableFlags' => [ ChangeTagsHandler::VANDALISM_TAG ],
				'expectedFlagReads' => 1,
				'expectedCanView' => true,
			],
			'Viewer with all rights and a visible flag when the queue is disabled' => [
				'isQueueEnabled' => false,
				'viewerRights' => [ 'block', 'deletedhistory', 'abusereview-vandalism-alpha-tester' ],
				'viewableFlags' => [ ChangeTagsHandler::VANDALISM_TAG ],
				'expectedFlagReads' => 0,
				'expectedCanView' => false,
			],
		];
	}
}
