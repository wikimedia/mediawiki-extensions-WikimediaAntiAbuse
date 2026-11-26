<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Services;

use MediaWiki\ChangeTags\ChangeTagsStore;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Extension\WikimediaAntiAbuse\Hooks\Handlers\ChangeTagsHandler;
use MediaWiki\Permissions\Authority;

class AbuseReviewEnabledTagsProvider {

	/** @internal Only for use by ServiceWiring.php */
	public const array CONSTRUCTOR_OPTIONS = [
		'WikimediaAntiAbuseEnablePersonalInfoTag',
		'WikimediaAntiAbuseEnableVandalismTag',
		'WikimediaAntiAbuseEnableLinkSpamTag',
	];

	public function __construct(
		private readonly ServiceOptions $options,
		private readonly ChangeTagsStore $changeTagsStore
	) {
		$this->options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/**
	 * Returns all enabled reviewable tags (not including the verdict tags).
	 * Does not consider whether the user can see the tags, so appropriately redact these when
	 * displaying them.
	 *
	 * @return string[]
	 */
	public function getEnabledReviewableTags(): array {
		$enabledReviewableTags = [];
		if ( $this->options->get( 'WikimediaAntiAbuseEnablePersonalInfoTag' ) ) {
			$enabledReviewableTags[] = ChangeTagsHandler::PERSONAL_INFO_TAG;
		}
		if ( $this->options->get( 'WikimediaAntiAbuseEnableVandalismTag' ) ) {
			$enabledReviewableTags[] = ChangeTagsHandler::VANDALISM_TAG;
		}
		if ( $this->options->get( 'WikimediaAntiAbuseEnableLinkSpamTag' ) ) {
			$enabledReviewableTags[] = ChangeTagsHandler::LINK_SPAM_TAG;
		}

		return $enabledReviewableTags;
	}

	/**
	 * Returns the enabled reviewable tags that the viewer can see.
	 *
	 * @return string[]
	 */
	public function getViewableReviewableTags( Authority $viewer ): array {
		return $this->changeTagsStore->filterViewableTags( $this->getEnabledReviewableTags(), $viewer );
	}

	/**
	 * Returns all enabled abuse review tags, including the associated verdict tags.
	 * Does not consider whether the user can see the tags, so appropriately redact these when
	 * displaying them.
	 *
	 * @return string[]
	 */
	public function getAllEnabledTags(): array {
		$tags = $this->getEnabledReviewableTags();
		foreach ( ChangeTagsHandler::REVIEWABLE_TAGS as $tag => $verdictTags ) {
			if ( !in_array( $tag, $tags, true ) ) {
				continue;
			}
			$tags = array_merge( $tags, array_values( $verdictTags ) );
		}

		return $tags;
	}
}
