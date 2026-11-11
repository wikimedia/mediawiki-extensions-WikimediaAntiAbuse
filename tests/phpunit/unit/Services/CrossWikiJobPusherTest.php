<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Unit\Services;

use MediaWiki\Extension\WikimediaAntiAbuse\Services\CrossWikiJobPusher;
use MediaWiki\JobQueue\IJobSpecification;
use MediaWiki\JobQueue\JobQueueGroupFactory;
use MediaWikiUnitTestCase;
use Psr\Log\NullLogger;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Services\CrossWikiJobPusher
 */
class CrossWikiJobPusherTest extends MediaWikiUnitTestCase {

	public function testDoesNothingWithoutCentralAuth(): void {
		$pusher = new CrossWikiJobPusher(
			$this->createNoOpMock( JobQueueGroupFactory::class ),
			new NullLogger(),
			false,
			'currentwiki'
		);

		$pusher->pushToOtherAttachedWikis( 'Blocked user', $this->createNoOpMock( IJobSpecification::class ) );
	}
}
