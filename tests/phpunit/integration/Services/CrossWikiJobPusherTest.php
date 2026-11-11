<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration\Services;

use CentralAuthTestUser;
use LogicException;
use MediaWiki\Extension\WikimediaAntiAbuse\Services\CrossWikiJobPusher;
use MediaWiki\JobQueue\Exceptions\JobQueueError;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWiki\JobQueue\JobQueueGroupFactory;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Services\CrossWikiJobPusher
 * @group Database
 */
class CrossWikiJobPusherTest extends MediaWikiIntegrationTestCase {

	private const string USER_NAME = 'Globally blocked user';

	private JobQueueGroupFactory&MockObject $jobQueueGroupFactory;
	private CrossWikiJobPusher $pusher;
	private JobSpecification $jobSpec;

	protected function setUp(): void {
		parent::setUp();

		$this->markTestSkippedIfExtensionNotLoaded( 'CentralAuth' );
		$currentWikiId = WikiMap::getCurrentWikiId();
		( new CentralAuthTestUser(
			self::USER_NAME,
			'password',
			[],
			[
				[ $currentWikiId, 'primary' ],
				[ 'firstwiki', 'primary' ],
				[ 'secondwiki', 'primary' ],
				[ 'thirdwiki', 'primary' ],
			]
		) )->save( $this->getDb() );
		$this->jobQueueGroupFactory = $this->createMock( JobQueueGroupFactory::class );
		$this->pusher = new CrossWikiJobPusher( $this->jobQueueGroupFactory, new NullLogger(), true, $currentWikiId );
		$this->jobSpec = new JobSpecification( 'null', [] );
	}

	public function testPushesToEachOtherAttachedWiki(): void {
		$jobQueueGroup = $this->createMock( JobQueueGroup::class );
		$jobQueueGroup->expects( $this->exactly( 3 ) )
			->method( 'lazyPush' )
			->with( $this->identicalTo( $this->jobSpec ) );
		$wikiIds = [];
		$this->jobQueueGroupFactory->expects( $this->exactly( 3 ) )
			->method( 'makeJobQueueGroup' )
			->willReturnCallback( static function ( string $wikiId ) use ( &$wikiIds, $jobQueueGroup ): JobQueueGroup {
				$wikiIds[] = $wikiId;

				return $jobQueueGroup;
			} );

		$this->pusher->pushToOtherAttachedWikis( self::USER_NAME, $this->jobSpec );

		$this->assertArrayEquals(
			[ 'firstwiki', 'secondwiki', 'thirdwiki' ],
			$wikiIds,
			false,
			false,
			'The job goes to each wiki where the account is attached, except this wiki'
		);
	}

	public function testContinuesAfterAFailedWiki(): void {
		$failingJobQueueGroup = $this->createMock( JobQueueGroup::class );
		$failingJobQueueGroup->expects( $this->once() )
			->method( 'lazyPush' )
			->with( $this->identicalTo( $this->jobSpec ) )
			->willThrowException( new JobQueueError( 'Push failed' ) );
		$jobQueueGroup = $this->createMock( JobQueueGroup::class );
		$jobQueueGroup->expects( $this->once() )
			->method( 'lazyPush' )
			->with( $this->identicalTo( $this->jobSpec ) );
		$this->jobQueueGroupFactory->expects( $this->exactly( 3 ) )
			->method( 'makeJobQueueGroup' )
			->willReturnCallback( static fn ( string $wikiId ): JobQueueGroup => match ( $wikiId ) {
				'firstwiki' => throw new LogicException( 'Unknown wiki' ),
				'secondwiki' => $failingJobQueueGroup,
				'thirdwiki' => $jobQueueGroup,
			} );

		$this->pusher->pushToOtherAttachedWikis( self::USER_NAME, $this->jobSpec );
	}
}
