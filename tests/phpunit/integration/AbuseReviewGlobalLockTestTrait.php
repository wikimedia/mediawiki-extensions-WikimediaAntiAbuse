<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration;

use CentralAuthTestUser;
use MediaWiki\User\UserIdentity;
use MediaWiki\WikiMap\WikiMap;

/**
 * Helper trait for tests that need a global account, locked or not, attached to a local account.
 * For use in classes extending {@link \MediaWikiIntegrationTestCase}, when CentralAuth is loaded.
 */
trait AbuseReviewGlobalLockTestTrait {

	/** Saves a global account that is attached to the local account. */
	protected function createGlobalAccount( UserIdentity $user, bool $isLocked ): void {
		$userName = $user->getName();
		// A central ID that differs from the local ID, so that tests can tell them apart.
		$attributes = [ 'gu_id' => $user->getId() + 1000, 'gu_locked' => (int)$isLocked ];
		$attachedWikis = [ [ WikiMap::getCurrentWikiId(), 'new' ] ];
		$centralAuthUser = new CentralAuthTestUser( $userName, 'password', $attributes, $attachedWikis );
		$centralAuthUser->save( $this->getDb() );
		// CentralAuthTestUser does not set the local ID of the attached account.
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'localuser' )
			->set( [ 'lu_local_id' => $user->getId() ] )
			->where( [ 'lu_name' => $userName ] )
			->caller( __METHOD__ )
			->execute();
	}
}
