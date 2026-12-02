<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers;

use LogicException;
use MediaWiki\ChangeTags\Hook\ChangeTagsListActiveHook;
use MediaWiki\ChangeTags\Hook\ListDefinedTagsHook;
use MediaWiki\ChangeTags\Hook\ListRestrictedTagsHook;
use MediaWiki\Config\Config;

class ChangeTagsHandler implements ListDefinedTagsHook, ListRestrictedTagsHook, ChangeTagsListActiveHook {

	public const string PERSONAL_INFO_TAG = 'mw-private-personal-info';
	public const string PERSONAL_INFO_FALSE_POSITIVE_TAG = 'mw-private-personal-info-false-positive';
	public const string PERSONAL_INFO_NO_FURTHER_ACTION_TAG = 'mw-private-personal-info-no-further-action';

	public const string VANDALISM_TAG = 'mw-private-vandalism';
	public const string VANDALISM_FALSE_POSITIVE_TAG = 'mw-private-vandalism-false-positive';
	public const string VANDALISM_NO_FURTHER_ACTION_TAG = 'mw-private-vandalism-no-further-action';

	public const string LINK_SPAM_TAG = 'mw-private-link-spam';
	public const string LINK_SPAM_FALSE_POSITIVE_TAG = 'mw-private-link-spam-false-positive';
	public const string LINK_SPAM_NO_FURTHER_ACTION_TAG = 'mw-private-link-spam-no-further-action';

	/**
	 * Maps each abuse review tag to its review-verdict tags. Each verdict tag is
	 * specific to one flag so it inherits that flag's view rights.
	 */
	public const array REVIEWABLE_TAGS = [
		self::PERSONAL_INFO_TAG => [
			'falsePositive' => self::PERSONAL_INFO_FALSE_POSITIVE_TAG,
			'noFurtherAction' => self::PERSONAL_INFO_NO_FURTHER_ACTION_TAG,
		],
		self::VANDALISM_TAG => [
			'falsePositive' => self::VANDALISM_FALSE_POSITIVE_TAG,
			'noFurtherAction' => self::VANDALISM_NO_FURTHER_ACTION_TAG,
		],
		self::LINK_SPAM_TAG => [
			'falsePositive' => self::LINK_SPAM_FALSE_POSITIVE_TAG,
			'noFurtherAction' => self::LINK_SPAM_NO_FURTHER_ACTION_TAG,
		],
	];

	/** Maps each abuse review and verdict tag to the rights that let a user see the tag. */
	private const array TAG_VIEW_RIGHTS = [
		self::PERSONAL_INFO_TAG => [ 'viewsuppressed', 'suppressrevision' ],
		self::PERSONAL_INFO_FALSE_POSITIVE_TAG => [ 'viewsuppressed', 'suppressrevision' ],
		self::PERSONAL_INFO_NO_FURTHER_ACTION_TAG => [ 'viewsuppressed', 'suppressrevision' ],
		self::VANDALISM_TAG => [ 'abusereview-vandalism-alpha-tester' ],
		self::VANDALISM_FALSE_POSITIVE_TAG => [ 'abusereview-vandalism-alpha-tester' ],
		self::VANDALISM_NO_FURTHER_ACTION_TAG => [ 'abusereview-vandalism-alpha-tester' ],
		self::LINK_SPAM_TAG => [ 'abusereview-vandalism-alpha-tester' ],
		self::LINK_SPAM_FALSE_POSITIVE_TAG => [ 'abusereview-vandalism-alpha-tester' ],
		self::LINK_SPAM_NO_FURTHER_ACTION_TAG => [ 'abusereview-vandalism-alpha-tester' ],
	];

	public function __construct( private readonly Config $config ) {
	}

	/** @inheritDoc */
	public function onListDefinedTags( &$tags ): void {
		$tags = array_merge( $tags, $this->getEnabledTags() );
	}

	/** @inheritDoc */
	public function onChangeTagsListActive( &$tags ): void {
		$tags = array_merge( $tags, $this->getEnabledTags() );
	}

	/** @inheritDoc */
	public function onListRestrictedTags( array &$restrictedTags ): void {
		foreach ( $this->getEnabledTags() as $tag ) {
			$restrictedTags[$tag] = self::TAG_VIEW_RIGHTS[$tag];

			// If the queue of the tag is out of the alpha test, also let rollbackers see the queue
			if ( $this->isTagOutOfAlphaTest( $tag ) ) {
				$restrictedTags[$tag][] = 'rollback';
			}
		}
	}

	/**
	 * Returns true if the tag is in a queue that has an alpha test and that alpha test is off.
	 * A tag in a queue without an alpha test (such as the personal info queue) always returns false.
	 */
	private function isTagOutOfAlphaTest( string $tag ): bool {
		$alphaConfigByBaseTag = [
			self::VANDALISM_TAG => 'WikimediaAntiAbuseVandalismTagInAlphaTest',
			self::LINK_SPAM_TAG => 'WikimediaAntiAbuseLinkSpamTagInAlphaTest',
		];
		foreach ( $alphaConfigByBaseTag as $baseTag => $alphaConfigName ) {
			$familyTags = [ $baseTag, ...array_values( self::REVIEWABLE_TAGS[$baseTag] ) ];
			if ( in_array( $tag, $familyTags, true ) ) {
				return !$this->config->get( $alphaConfigName );
			}
		}

		return false;
	}

	/**
	 * Every enabled abuse review tag: each flag, then its verdict tags. All three hooks
	 * read this list, so a new tag cannot be defined without also being restricted.
	 *
	 * @return string[]
	 */
	private function getEnabledTags(): array {
		$tags = [];
		foreach ( self::REVIEWABLE_TAGS as $baseTag => $verdictTags ) {
			if ( $this->isTagEnabled( $baseTag ) ) {
				$tags[] = $baseTag;
				$tags = array_merge( $tags, array_values( $verdictTags ) );
			}
		}

		return $tags;
	}

	private function isTagEnabled( string $tag ): bool {
		return match ( $tag ) {
			self::PERSONAL_INFO_TAG => $this->isPersonalInfoTagEnabled(),
			self::VANDALISM_TAG => $this->isVandalismTagEnabled(),
			self::LINK_SPAM_TAG => $this->isLinkSpamTagEnabled(),
			default => throw new LogicException( "Unknown tag: $tag" ),
		};
	}

	private function isPersonalInfoTagEnabled(): bool {
		return $this->config->get( 'WikimediaAntiAbuseEnablePersonalInfoTag' );
	}

	private function isVandalismTagEnabled(): bool {
		return $this->config->get( 'WikimediaAntiAbuseEnableVandalismTag' );
	}

	private function isLinkSpamTagEnabled(): bool {
		return $this->config->get( 'WikimediaAntiAbuseEnableLinkSpamTag' );
	}
}
