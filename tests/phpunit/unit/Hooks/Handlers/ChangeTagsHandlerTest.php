<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Unit\Hooks\Handlers;

use LogicException;
use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler;
use MediaWikiUnitTestCase;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler
 */
class ChangeTagsHandlerTest extends MediaWikiUnitTestCase {

	/** @dataProvider provideChangeTagRegistration */
	public function testChangeTagRegistration(
		bool $personalInfoTagEnabled,
		bool $vandalismTagEnabled,
		bool $vandalismTagInAlphaTest,
		bool $linkSpamTagEnabled,
		bool $linkSpamTagInAlphaTest,
		array $expectedDefinedTags,
		array $expectedRestrictedTags
	): void {
		$changeTagsHandler = new ChangeTagsHandler(
			new HashConfig( [
				'WikimediaAntiAbuseEnablePersonalInfoTag' => $personalInfoTagEnabled,
				'WikimediaAntiAbuseEnableVandalismTag' => $vandalismTagEnabled,
				'WikimediaAntiAbuseVandalismTagInAlphaTest' => $vandalismTagInAlphaTest,
				'WikimediaAntiAbuseEnableLinkSpamTag' => $linkSpamTagEnabled,
				'WikimediaAntiAbuseLinkSpamTagInAlphaTest' => $linkSpamTagInAlphaTest,
			] )
		);

		$definedTags = [];
		$changeTagsHandler->onListDefinedTags( $definedTags );
		$this->assertSame( $expectedDefinedTags, $definedTags );

		$activeTags = [];
		$changeTagsHandler->onChangeTagsListActive( $activeTags );
		$this->assertSame( $expectedDefinedTags, $activeTags );

		$restrictedTags = [];
		$changeTagsHandler->onListRestrictedTags( $restrictedTags );
		$this->assertArrayEquals(
			$expectedRestrictedTags,
			$restrictedTags,
			false,
			true
		);
	}

	public static function provideChangeTagRegistration(): array {
		return [
			'Tag not enabled' => [
				'personalInfoTagEnabled' => false,
				'vandalismTagEnabled' => false,
				'vandalismTagInAlphaTest' => false,
				'linkSpamTagEnabled' => false,
				'linkSpamTagInAlphaTest' => true,
				'expectedDefinedTags' => [],
				'expectedRestrictedTags' => [],
			],
			'Personal info tag enabled' => [
				'personalInfoTagEnabled' => true,
				'vandalismTagEnabled' => false,
				'vandalismTagInAlphaTest' => false,
				'linkSpamTagEnabled' => false,
				'linkSpamTagInAlphaTest' => true,
				'expectedDefinedTags' => [
					'mw-private-personal-info',
					'mw-private-personal-info-false-positive',
					'mw-private-personal-info-no-further-action',
				],
				'expectedRestrictedTags' => [
					'mw-private-personal-info' => [ 'viewsuppressed', 'suppressrevision' ],
					'mw-private-personal-info-false-positive' => [ 'viewsuppressed', 'suppressrevision' ],
					'mw-private-personal-info-no-further-action' => [ 'viewsuppressed', 'suppressrevision' ],
				],
			],
			'Vandalism tag enabled in alpha test' => [
				'personalInfoTagEnabled' => false,
				'vandalismTagEnabled' => true,
				'vandalismTagInAlphaTest' => true,
				'linkSpamTagEnabled' => false,
				'linkSpamTagInAlphaTest' => true,
				'expectedDefinedTags' => [
					'mw-private-vandalism',
					'mw-private-vandalism-false-positive',
					'mw-private-vandalism-no-further-action',
				],
				'expectedRestrictedTags' => [
					'mw-private-vandalism' => [ 'abusereview-vandalism-alpha-tester' ],
					'mw-private-vandalism-false-positive' => [ 'abusereview-vandalism-alpha-tester' ],
					'mw-private-vandalism-no-further-action' => [ 'abusereview-vandalism-alpha-tester' ],
				],
			],
			'Link spam tag enabled' => [
				'personalInfoTagEnabled' => false,
				'vandalismTagEnabled' => false,
				'vandalismTagInAlphaTest' => false,
				'linkSpamTagEnabled' => true,
				'linkSpamTagInAlphaTest' => true,
				'expectedDefinedTags' => [
					'mw-private-link-spam',
					'mw-private-link-spam-false-positive',
					'mw-private-link-spam-no-further-action',
				],
				'expectedRestrictedTags' => [
					'mw-private-link-spam' => [ 'abusereview-vandalism-alpha-tester' ],
					'mw-private-link-spam-false-positive' => [ 'abusereview-vandalism-alpha-tester' ],
					'mw-private-link-spam-no-further-action' => [ 'abusereview-vandalism-alpha-tester' ],
				],
			],
			'All tags enabled' => [
				'personalInfoTagEnabled' => true,
				'vandalismTagEnabled' => true,
				'vandalismTagInAlphaTest' => false,
				'linkSpamTagEnabled' => true,
				'linkSpamTagInAlphaTest' => false,
				'expectedDefinedTags' => [
					'mw-private-personal-info',
					'mw-private-personal-info-false-positive',
					'mw-private-personal-info-no-further-action',
					'mw-private-vandalism',
					'mw-private-vandalism-false-positive',
					'mw-private-vandalism-no-further-action',
					'mw-private-link-spam',
					'mw-private-link-spam-false-positive',
					'mw-private-link-spam-no-further-action',
				],
				'expectedRestrictedTags' => [
					'mw-private-personal-info' => [ 'viewsuppressed', 'suppressrevision' ],
					'mw-private-personal-info-false-positive' => [ 'viewsuppressed', 'suppressrevision' ],
					'mw-private-personal-info-no-further-action' => [ 'viewsuppressed', 'suppressrevision' ],
					'mw-private-vandalism' => [ 'abusereview-vandalism-alpha-tester', 'rollback' ],
					'mw-private-vandalism-false-positive' => [ 'abusereview-vandalism-alpha-tester', 'rollback' ],
					'mw-private-vandalism-no-further-action' => [ 'abusereview-vandalism-alpha-tester', 'rollback' ],
					'mw-private-link-spam' => [ 'abusereview-vandalism-alpha-tester', 'rollback' ],
					'mw-private-link-spam-false-positive' => [ 'abusereview-vandalism-alpha-tester', 'rollback' ],
					'mw-private-link-spam-no-further-action' => [ 'abusereview-vandalism-alpha-tester', 'rollback' ],
				],
			],
		];
	}

	public function testIsTagEnabledWhenUnknownTagProvided(): void {
		$changeTagsHandler = new ChangeTagsHandler( new HashConfig() );

		$this->expectException( LogicException::class );
		$this->expectExceptionMessage( 'Unknown tag: mw-private-unknown' );
		TestingAccessWrapper::newFromObject( $changeTagsHandler )->isTagEnabled( 'mw-private-unknown' );
	}
}
