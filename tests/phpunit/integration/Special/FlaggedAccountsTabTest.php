<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration\Special;

use MediaWiki\Block\DatabaseBlockStore;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\FlaggedAccountCaseProperties;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseManager;
use MediaWiki\Extension\WikimediaAntiAbuse\Special\FlaggedAccountsTab;
use MediaWiki\Permissions\Authority;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Special\FlaggedAccountsTab
 * @group Database
 */
class FlaggedAccountsTabTest extends MediaWikiIntegrationTestCase {

	use MockAuthorityTrait;

	private const AbuseReviewAccountQueue QUEUE = AbuseReviewAccountQueue::FLAGGED_EDITS;
	private const array VANDALISM_FLAGS = [
		FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . ChangeTagsHandler::VANDALISM_TAG =>
			FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD,
	];

	private FlaggedAccountsTab $flaggedAccountsTab;
	private AbuseReviewAccountCaseManager $caseManager;
	private DatabaseBlockStore $blockStore;
	private Authority $viewer;

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			'WikimediaAntiAbuseEnableVandalismTag' => true,
			'WikimediaAntiAbuseEnableFlaggedAccountsQueue' => true,
		] );
		$services = $this->getServiceContainer();
		$this->flaggedAccountsTab = $services->get( 'WikimediaAntiAbuseFlaggedAccountsTab' );
		$this->caseManager = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseManager' );
		$this->blockStore = $services->getDatabaseBlockStore();
		$services->getActorNormalization()->acquireActorId(
			UserIdentityValue::newExternal( 'imported', 'Offset' ),
			$this->getDb()
		);
		$this->viewer = $this->mockRegisteredAuthorityWithPermissions(
			[ 'block', 'deletedhistory', 'abusereview-vandalism-alpha-tester' ]
		);
	}

	/** @dataProvider provideCaseCounts */
	public function testGetCaseCount(
		int $unblockedCases,
		int $blockedCases,
		int $countCap,
		int $expectedCount,
		bool $expectedIsReadLimitReached
	): void {
		ConvertibleTimestamp::setFakeTime( '20261101000000' );
		for ( $i = 0; $i < $unblockedCases; $i++ ) {
			$this->openCase();
		}
		ConvertibleTimestamp::setFakeTime( '20261102000000' );
		for ( $i = 0; $i < $blockedCases; $i++ ) {
			$this->openCase( isBlocked: true );
		}

		$this->assertSame(
			[ $expectedCount, $expectedIsReadLimitReached ],
			$this->flaggedAccountsTab->getCaseCount( $this->viewer, $countCap ),
			'The count is exact up to the cap, one more above the cap, and stops at the read limit'
		);
	}

	public static function provideCaseCounts(): array {
		return [
			'Cases end on the first page, at the cap' => [
				'unblockedCases' => 2,
				'blockedCases' => 0,
				'countCap' => 2,
				'expectedCount' => 2,
				'expectedIsReadLimitReached' => false,
			],
			'At the cap on a full first page, above the cap on the second page' => [
				'unblockedCases' => 4,
				'blockedCases' => 1,
				'countCap' => 2,
				'expectedCount' => 3,
				'expectedIsReadLimitReached' => false,
			],
			'Exact count when blocked cases fill the first 3 pages' => [
				'unblockedCases' => 1,
				'blockedCases' => 6,
				'countCap' => 1,
				'expectedCount' => 1,
				'expectedIsReadLimitReached' => false,
			],
			'Read limit reached when blocked cases fill the first 10 pages' => [
				'unblockedCases' => 2,
				'blockedCases' => 19,
				'countCap' => 1,
				'expectedCount' => 1,
				'expectedIsReadLimitReached' => true,
			],
		];
	}

	private function openCase( bool $isBlocked = false ): void {
		$account = $this->getMutableTestUser()->getUserIdentity();
		$this->caseManager->openCase( $account, self::QUEUE, self::VANDALISM_FLAGS );
		if ( $isBlocked ) {
			$this->blockStore->insertBlockWithParams( [
				'targetUser' => $account,
				'by' => $this->getTestSysop()->getUser(),
			] );
		}
	}
}
