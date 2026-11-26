<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration;

use CentralAuthTestUser;
use MediaWiki\Extension\CentralAuth\User\CentralAuthUser;
use MediaWiki\User\UserIdentity;
use MediaWiki\WikiMap\WikiMap;

/**
 * Helper trait for tests that need a global account, locked, suppressed or neither, attached to a local account.
 * For use in classes extending {@link \MediaWikiIntegrationTestCase}, when CentralAuth is loaded.
 */
trait AbuseReviewGlobalLockTestTrait {

	/** Saves a global account that is attached to the local account. */
	protected function createGlobalAccount(
		UserIdentity $user,
		bool $isLocked,
		int $hiddenLevel = CentralAuthUser::HIDDEN_LEVEL_NONE
	): void {
		$userName = $user->getName();
		// A central ID that differs from the local ID, so that tests can tell them apart.
		$attributes = [
			'gu_id' => $user->getId() + 1000,
			'gu_locked' => (int)$isLocked,
			'gu_hidden_level' => $hiddenLevel,
		];
		$attachedWikis = [ [ WikiMap::getCurrentWikiId(), 'new' ] ];
		$centralAuthUser = new CentralAuthTestUser( $userName, 'password', $attributes, $attachedWikis );
		$centralAuthUser->save( $this->getDb() );
	}
}
