<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration\Maintenance;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\FlaggedAccountCaseProperties;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler;
use MediaWiki\Extension\WikimediaAntiAbuse\Maintenance\BackfillFlaggedAccountsQueue;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\User\User;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Maintenance\BackfillFlaggedAccountsQueue
 * @group Database
 */
class BackfillFlaggedAccountsQueueTest extends MaintenanceBaseTestCase {

	use TempUserTestTrait;

	private const array ALL_FLAGS = [
		ChangeTagsHandler::PERSONAL_INFO_TAG,
		ChangeTagsHandler::VANDALISM_TAG,
		ChangeTagsHandler::LINK_SPAM_TAG,
	];

	private const string IMPORTED_TIME = '20260105000000';
	private const string RECENT_IMPORTED_TIME = '20260115000000';
	private const string FIRST_TIME = '20260201000000';
	private const string LATEST_TIME = '20260203000000';
	private const string RUN_TIME = '20260210000000';

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			'WikimediaAntiAbuseEnableFlaggedAccountsQueue' => true,
			'WikimediaAntiAbuseEnablePersonalInfoTag' => true,
			'WikimediaAntiAbuseEnableVandalismTag' => true,
			'WikimediaAntiAbuseEnableLinkSpamTag' => true,
		] );
		$this->clearHook( 'ChangeTagsAfterUpdateTags' );
	}

	protected function getMaintenanceClass(): string {
		return BackfillFlaggedAccountsQueue::class;
	}

	public function testOpensCasesOfFlaggedAccounts(): void {
		$accountWithOnlyDeletedEdits = $this->getMutableTestUser()->getUser();
		$account = $this->getMutableTestUser()->getUser();
		$editsPerAccount = (int)ceil( FlaggedAccountCaseProperties::FLAGGED_EDIT_THRESHOLD / count( self::ALL_FLAGS ) );
		for ( $i = 0; $i < $editsPerAccount; $i++ ) {
			$deletedEdit = $this->makeEdit( $accountWithOnlyDeletedEdits, self::ALL_FLAGS, self::FIRST_TIME );
			$this->deletePage( $deletedEdit->getPage() );
			$this->makeEdit( $account, self::ALL_FLAGS, self::FIRST_TIME );
		}

		ConvertibleTimestamp::setFakeTime( self::RUN_TIME );
		// Batches of one, so that the script reads and queues more than one batch.
		$this->maintenance->loadWithArgv( [ '--batch-size', '1', '--sleep', '0' ] );
		$this->maintenance->execute();
		$this->runJobs();

		$this->newSelectQueryBuilder()
			->select( [ 'arc_actor', 'arc_updated_timestamp' ] )
			->from( 'abuse_review_case' )
			->orderBy( 'arc_actor' )
			->caller( __METHOD__ )
			->assertResultSet( [
				[ $accountWithOnlyDeletedEdits->getActorId(), $this->getDb()->timestamp( self::RUN_TIME ) ],
				[ $account->getActorId(), $this->getDb()->timestamp( self::RUN_TIME ) ],
			] );
	}

	public function testSkipsAnonymousOldAndUnflaggedEdits(): void {
		$this->disableAutoCreateTempUser();
		$accountWithTwoRecentFlags = $this->getMutableTestUser()->getUser();
		$anonymousAuthor = $this->getServiceContainer()->getUserFactory()->newAnonymous( '127.0.0.1' );
		$accountWithImportedRevision = $this->getMutableTestUser()->getUser();
		$this->makeEdit( $accountWithTwoRecentFlags, [ ChangeTagsHandler::VANDALISM_TAG ], self::FIRST_TIME );
		$this->makeEdit( $accountWithTwoRecentFlags, [ ChangeTagsHandler::LINK_SPAM_TAG ], self::LATEST_TIME );
		$this->makeEdit( $this->getMutableTestUser()->getUser(), [ 'mw-rollback' ], self::LATEST_TIME );
		// An imported revision gets a new ID, but keeps its old time.
		$this->makeEdit( $accountWithImportedRevision, self::ALL_FLAGS, self::IMPORTED_TIME );
		$this->makeEdit( $anonymousAuthor, self::ALL_FLAGS, self::RECENT_IMPORTED_TIME );

		ConvertibleTimestamp::setFakeTime( self::RUN_TIME );
		$this->maintenance->setOption( 'sleep', 0 );
		$this->expectOutputRegex( '/Accounts with flagged edits: 1\./' );
		$this->maintenance->execute();
	}

	public function testFailsWhenQueueIsDisabled(): void {
		$this->overrideConfigValue( 'WikimediaAntiAbuseEnableFlaggedAccountsQueue', false );

		$this->expectCallToFatalError();
		$this->expectOutputString( 'The Flagged accounts queue must be enabled to run the backfill script.' . PHP_EOL );
		$this->maintenance->execute();
	}

	public function testDoesNothingWhenAllFlagsAreDisabled(): void {
		$account = $this->getMutableTestUser()->getUser();
		// The flags exist, so that only the config can stop the script.
		$this->makeEdit( $account, self::ALL_FLAGS, self::FIRST_TIME );
		$this->overrideConfigValues( [
			'WikimediaAntiAbuseEnablePersonalInfoTag' => false,
			'WikimediaAntiAbuseEnableVandalismTag' => false,
			'WikimediaAntiAbuseEnableLinkSpamTag' => false,
		] );

		$this->expectOutputString( 'No edit has an enabled flag. Nothing to do.' . PHP_EOL );
		$this->maintenance->execute();
	}

	private function makeEdit( User $author, array $tags, string $time ): RevisionRecord {
		ConvertibleTimestamp::setFakeTime( $time );
		$status = $this->editPage( $this->getNonexistingTestPage(), 'test content', performer: $author );
		$this->assertStatusGood( $status );
		$revision = $status->getNewRevision();
		$this->getServiceContainer()->getChangeTagsStore()->addTags( $tags, null, $revision->getId() );

		return $revision;
	}
}
