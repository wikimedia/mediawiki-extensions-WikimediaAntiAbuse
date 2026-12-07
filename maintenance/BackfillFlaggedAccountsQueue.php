<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Maintenance;

use MediaWiki\Extension\WikimediaAntiAbuse\Jobs\RecountFlaggedEditsJob;
use MediaWiki\Maintenance\Maintenance;
use Wikimedia\LightweightObjectStore\ExpirationAwareness;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

// @codeCoverageIgnoreStart
$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";
// @codeCoverageIgnoreEnd

class BackfillFlaggedAccountsQueue extends Maintenance {

	private const array REVISION_TABLES = [
		'revision' => [ 'rev_id', 'rev_actor', 'rev_timestamp' ],
		'archive' => [ 'ar_rev_id', 'ar_actor', 'ar_timestamp' ],
	];

	private IReadableDatabase $dbr;

	/** @var int[] */
	private array $tagIds;

	private string $ageLimit;

	public function __construct() {
		parent::__construct();
		$this->addDescription(
			'Queues a job for each account with flagged edits, which opens or updates its Flagged accounts case. ' .
			'Run it right after you set $wgWikimediaAntiAbuseEnableFlaggedAccountsQueue to true.'
		);
		$this->addOption( 'sleep', 'The number of seconds to sleep between batches (default 1 second)', false, true );
		$this->requireExtension( 'WikimediaAntiAbuse' );
		$this->setBatchSize( 1000 );
	}

	public function execute(): void {
		$services = $this->getServiceContainer();
		if ( !$services->getMainConfig()->get( 'WikimediaAntiAbuseEnableFlaggedAccountsQueue' ) ) {
			$this->fatalError( 'The Flagged accounts queue must be enabled to run the backfill script.' );
		}

		$enabledFlags = $services->get( 'WikimediaAntiAbuseAbuseReviewEnabledTagsProvider' )
			->getEnabledReviewableTags();
		$tagIds = $services->getChangeTagsStore()->getTagIdsFromNames( $enabledFlags );
		if ( !$tagIds ) {
			$this->output( 'No edit has an enabled flag. Nothing to do.' . PHP_EOL );

			return;
		}

		$this->tagIds = array_values( $tagIds );
		$this->dbr = $this->getAnalyticsReplica();
		$this->ageLimit = $this->dbr->timestamp(
			ConvertibleTimestamp::time() -
				RecountFlaggedEditsJob::MAX_FLAGGED_EDIT_AGE_DAYS * ExpirationAwareness::TTL_DAY
		);
		$this->queueRecountJobs(
			$this->getFlaggedRevisionIdsInTable( 'revision' ) + $this->getFlaggedRevisionIdsInTable( 'archive' )
		);
	}

	/**
	 * Returns one flagged revision ID per registered author in the table. Reads one batch of revision IDs at a time.
	 *
	 * @return array<int,int> Keyed by actor ID
	 */
	private function getFlaggedRevisionIdsInTable( string $table ): array {
		$startRevisionId = $this->getStartRevisionId( $table );
		if ( $startRevisionId === 0 ) {
			return [];
		}

		[ $revisionIdField, $actorField, $timestampField ] = self::REVISION_TABLES[$table];
		$maxRevisionId = (int)$this->dbr->newSelectQueryBuilder()
			->select( "MAX($revisionIdField)" )
			->from( $table )
			->caller( __METHOD__ )
			->fetchField();

		$batchSize = $this->getBatchSize();
		$revisionIdsByActor = [];
		for ( $batchStart = $startRevisionId; $batchStart <= $maxRevisionId; $batchStart += $batchSize ) {
			$batchEnd = $batchStart + $batchSize;
			$rows = $this->dbr->newSelectQueryBuilder()
				->select( [ 'ct_rev_id', 'actor_id' ] )
				->from( 'change_tag' )
				->join( $table, null, "$revisionIdField = ct_rev_id" )
				->join( 'actor', null, "actor_id = $actorField" )
				->where( [
					'ct_tag_id' => $this->tagIds,
					$this->dbr->expr( 'ct_rev_id', '>=', $batchStart ),
					$this->dbr->expr( 'ct_rev_id', '<', $batchEnd ),
					$this->dbr->expr( $timestampField, '>=', $this->ageLimit ),
					$this->dbr->expr( 'actor_user', '!=', null ),
				] )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $rows as $row ) {
				$revisionIdsByActor[(int)$row->actor_id] ??= (int)$row->ct_rev_id;
			}

			$this->output( "Read the flagged edits in the $table table before revision ID $batchEnd." . PHP_EOL );
		}

		return $revisionIdsByActor;
	}

	/**
	 * Returns the lowest ID of a flagged edit of the last 30 days in the table, or 0 if there is no such edit.
	 */
	private function getStartRevisionId( string $table ): int {
		[ $revisionIdField, , $timestampField ] = self::REVISION_TABLES[$table];

		return (int)$this->dbr->newSelectQueryBuilder()
			->select( 'MIN(ct_rev_id)' )
			->from( 'change_tag' )
			->join( $table, null, "$revisionIdField = ct_rev_id" )
			->where( [
				'ct_tag_id' => $this->tagIds,
				$this->dbr->expr( $timestampField, '>=', $this->ageLimit ),
			] )
			->caller( __METHOD__ )
			->fetchField();
	}

	/**
	 * @param array<int,int> $revisionIdsByActor Revision IDs keyed by actor ID
	 */
	private function queueRecountJobs( array $revisionIdsByActor ): void {
		$accountCount = count( $revisionIdsByActor );
		$this->output( "Accounts with flagged edits: $accountCount." . PHP_EOL );

		$jobQueueGroup = $this->getServiceContainer()->getJobQueueGroup();
		$queuedCount = 0;
		foreach ( $this->newBatchIterator( $revisionIdsByActor ) as $revisionIdsBatch ) {
			$jobSpecs = [];
			foreach ( $revisionIdsBatch as $revisionId ) {
				$jobSpecs[] = RecountFlaggedEditsJob::newSpec( $revisionId );
			}

			$jobQueueGroup->push( $jobSpecs );
			$queuedCount += count( $jobSpecs );
			sleep( (int)$this->getOption( 'sleep', 1 ) );
			$this->output( "Queued jobs for $queuedCount of $accountCount accounts." . PHP_EOL );
		}

		$this->output( "Done. Queued jobs for $queuedCount accounts." . PHP_EOL );
	}
}

// @codeCoverageIgnoreStart
$maintClass = BackfillFlaggedAccountsQueue::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
