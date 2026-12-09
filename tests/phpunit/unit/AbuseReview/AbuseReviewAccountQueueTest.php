<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Unit\AbuseReview;

use MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue;
use MediaWikiUnitTestCase;
use ValueError;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview\AbuseReviewAccountQueue
 */
class AbuseReviewAccountQueueTest extends MediaWikiUnitTestCase {

	public function testGetIdOfFlaggedEditsQueue(): void {
		$this->assertSame(
			1,
			AbuseReviewAccountQueue::FLAGGED_EDITS->getId(),
			'The flagged edits queue keeps the ID that its stored cases have'
		);
	}

	public function testGetViewRightsOfFlaggedEditsQueue(): void {
		$this->assertSame(
			[ 'block', 'deletedhistory' ],
			AbuseReviewAccountQueue::FLAGGED_EDITS->getViewRights()
		);
	}

	public function testGetEnableConfigNameOfFlaggedEditsQueue(): void {
		$this->assertSame(
			'WikimediaAntiAbuseEnableFlaggedAccountsQueue',
			AbuseReviewAccountQueue::FLAGGED_EDITS->getEnableConfigName()
		);
	}

	public function testGetIdIsUniqueForEachQueue(): void {
		$ids = [];
		foreach ( AbuseReviewAccountQueue::cases() as $queue ) {
			$ids[] = $queue->getId();
		}

		$this->assertSame( $ids, array_unique( $ids ), 'No two queues have the same ID' );
	}

	public function testFromIdReturnsTheQueueOfEachId(): void {
		foreach ( AbuseReviewAccountQueue::cases() as $queue ) {
			$this->assertSame(
				$queue,
				AbuseReviewAccountQueue::fromId( $queue->getId() ),
				'Each queue ID gives back its queue'
			);
		}
	}

	public function testFromIdRejectsAnUnknownId(): void {
		$this->expectException( ValueError::class );

		AbuseReviewAccountQueue::fromId( 0 );
	}
}
