<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration\Services;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewCase;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewShownCases;
use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\FlaggedAccountCaseProperties;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseLookup;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewAccountCaseManager;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewCaseUserLookup;
use MediaWiki\Permissions\Authority;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Services\AbuseReviewCaseUserLookup
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewShownCases
 * @group Database
 */
class AbuseReviewCaseUserLookupTest extends MediaWikiIntegrationTestCase {

	use MockAuthorityTrait;

	private AbuseReviewCaseUserLookup $caseUserLookup;
	private AbuseReviewAccountCaseManager $caseManager;
	private AbuseReviewAccountCaseLookup $caseLookup;
	private Authority $viewer;

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			'WikimediaAntiAbuseEnablePersonalInfoTag' => true,
			'WikimediaAntiAbuseEnableVandalismTag' => true,
			'WikimediaAntiAbuseEnableLinkSpamTag' => true,
		] );
		$services = $this->getServiceContainer();
		$this->caseUserLookup = $services->get( 'WikimediaAntiAbuseAbuseReviewCaseUserLookup' );
		$this->caseManager = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseManager' );
		$this->caseLookup = $services->get( 'WikimediaAntiAbuseAbuseReviewAccountCaseLookup' );
		$services->getActorNormalization()->acquireActorId(
			UserIdentityValue::newExternal( 'imported', 'Offset' ),
			$this->getDb()
		);
		$this->viewer = $this->mockRegisteredAuthorityWithPermissions( [ 'abusereview-vandalism-alpha-tester' ] );
	}

	public function testGetShownCasesDropsBlockedAccounts(): void {
		$unblockedAccount = $this->getMutableTestUser()->getUserIdentity();
		$blockedAccount = $this->getMutableTestUser()->getUserIdentity();
		$this->getServiceContainer()->getDatabaseBlockStore()->insertBlockWithParams( [
			'targetUser' => $blockedAccount,
			'by' => $this->getTestSysop()->getUser(),
		] );
		$unblockedCase = $this->openCase( $unblockedAccount, [ ChangeTagsHandler::VANDALISM_TAG => 3 ] );
		$blockedCase = $this->openCase( $blockedAccount, [ ChangeTagsHandler::VANDALISM_TAG => 3 ] );

		$shownCases = $this->caseUserLookup->getShownCases( [ $unblockedCase, $blockedCase ], $this->viewer );

		$expectedShownCases = new AbuseReviewShownCases(
			[ $unblockedCase ],
			[ $unblockedCase->actorId => $unblockedAccount ],
			[ $unblockedCase->id => [ ChangeTagsHandler::VANDALISM_TAG => 3 ] ]
		);
		$this->assertEquals(
			$expectedShownCases,
			$shownCases,
			'The lookup leaves out the case of the account with a sitewide block'
		);
	}

	public function testGetShownCasesKeepsOrderAndVisibleFlags(): void {
		$secondAccount = $this->getMutableTestUser()->getUserIdentity();
		$firstAccount = $this->getMutableTestUser()->getUserIdentity();
		$secondCase = $this->openCase(
			$secondAccount,
			[ ChangeTagsHandler::VANDALISM_TAG => 2, ChangeTagsHandler::LINK_SPAM_TAG => 1 ]
		);
		$firstCase = $this->openCase(
			$firstAccount,
			[
				ChangeTagsHandler::VANDALISM_TAG => 3,
				ChangeTagsHandler::PERSONAL_INFO_TAG => 1,
				ChangeTagsHandler::LINK_SPAM_TAG => 0,
			]
		);
		$cases = [ $firstCase, $secondCase ];

		$shownCases = $this->caseUserLookup->getShownCases( $cases, $this->viewer );

		$expectedShownCases = new AbuseReviewShownCases(
			[ $firstCase, $secondCase ],
			[ $firstCase->actorId => $firstAccount, $secondCase->actorId => $secondAccount ],
			[
				$firstCase->id => [ ChangeTagsHandler::VANDALISM_TAG => 3 ],
				$secondCase->id => [ ChangeTagsHandler::VANDALISM_TAG => 2, ChangeTagsHandler::LINK_SPAM_TAG => 1 ],
			]
		);
		$this->assertEquals(
			$expectedShownCases,
			$shownCases,
			'The lookup shows the cases in the given order, with the counts of the flags that the viewer can see'
		);
		$this->assertEquals(
			new AbuseReviewShownCases( [], [], [] ),
			$this->caseUserLookup->getShownCases( [], $this->viewer ),
			'The lookup shows no cases when it is given no cases'
		);
	}

	/** @dataProvider provideIsCaseShown */
	public function testIsCaseShown( array $flagCounts, bool $isBlocked, bool $expectedIsShown ): void {
		$account = $this->getMutableTestUser()->getUserIdentity();
		if ( $isBlocked ) {
			$this->getServiceContainer()->getDatabaseBlockStore()->insertBlockWithParams( [
				'targetUser' => $account,
				'by' => $this->getTestSysop()->getUser(),
			] );
		}
		$case = $this->openCase( $account, $flagCounts );

		$this->assertSame( $expectedIsShown, $this->caseUserLookup->isCaseShown( $case, $this->viewer ) );
	}

	public static function provideIsCaseShown(): array {
		return [
			'Enough visible flags' => [
				'flagCounts' => [
					ChangeTagsHandler::VANDALISM_TAG => FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD,
				],
				'isBlocked' => false,
				'expectedIsShown' => true,
			],
			'Too few visible flags' => [
				'flagCounts' => [
					ChangeTagsHandler::VANDALISM_TAG => FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD - 1,
					ChangeTagsHandler::PERSONAL_INFO_TAG => 1,
				],
				'isBlocked' => false,
				'expectedIsShown' => false,
			],
			'Enough visible flags on a blocked account' => [
				'flagCounts' => [
					ChangeTagsHandler::VANDALISM_TAG => FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD,
				],
				'isBlocked' => true,
				'expectedIsShown' => false,
			],
		];
	}

	private function openCase( UserIdentity $account, array $flagCounts ): AbuseReviewCase {
		$properties = [];
		foreach ( $flagCounts as $flag => $count ) {
			$properties[FlaggedAccountCaseProperties::FLAGGED_EDIT_COUNT_PREFIX . $flag] = $count;
		}
		$this->caseManager->openCase( $account, AbuseReviewAccountQueue::FLAGGED_EDITS, $properties );

		return $this->caseLookup->getCase( $account, AbuseReviewAccountQueue::FLAGGED_EDITS );
	}
}
