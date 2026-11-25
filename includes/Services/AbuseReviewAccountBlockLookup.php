<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Services;

use Generator;
use MediaWiki\Block\Block;
use MediaWiki\Block\DatabaseBlockStore;
use MediaWiki\Extension\CentralAuth\User\GlobalUserSelectQueryBuilderFactory;
use MediaWiki\Extension\GlobalBlocking\GlobalBlock;
use MediaWiki\Extension\GlobalBlocking\Services\GlobalBlockLookup;
use MediaWiki\User\CentralId\CentralIdLookup;
use MediaWiki\User\UserIdentity;

/**
 * Checks the blocks of the accounts in the AbuseReview queues.
 */
class AbuseReviewAccountBlockLookup {

	/**
	 * @param DatabaseBlockStore $blockStore
	 * @param CentralIdLookup $centralIdLookup
	 * @param GlobalBlockLookup|null $globalBlockLookup Null when GlobalBlocking is not installed
	 * @param GlobalUserSelectQueryBuilderFactory|null $globalUserSelectQueryBuilderFactory Null without CentralAuth
	 */
	public function __construct(
		private readonly DatabaseBlockStore $blockStore,
		private readonly CentralIdLookup $centralIdLookup,
		private readonly ?GlobalBlockLookup $globalBlockLookup,
		private readonly ?GlobalUserSelectQueryBuilderFactory $globalUserSelectQueryBuilderFactory,
	) {
	}

	/**
	 * Returns the IDs of the users that have an active sitewide block, local or global, or a global lock.
	 * Partial blocks do not count.
	 *
	 * @param UserIdentity[] $users
	 * @return int[]
	 */
	public function getBlockedUserIds( array $users ): array {
		if ( !$users ) {
			return [];
		}

		$blockedUserIds = [];
		foreach ( $this->getBlocks( $users ) as $block ) {
			$blockedUser = $block->getTargetUserIdentity();
			if ( $blockedUser && $block->isSitewide() ) {
				$blockedUserIds[] = $blockedUser->getId();
			}
		}
		$blockedUserIds = array_merge( $blockedUserIds, $this->getGloballyLockedUserIds( $users ) );

		return array_values( array_unique( $blockedUserIds ) );
	}

	/**
	 * Returns whether the user has an active indefinite sitewide block, local or global, or a global lock.
	 */
	public function isIndefinitelyBlocked( UserIdentity $user ): bool {
		foreach ( $this->getBlocks( [ $user ] ) as $block ) {
			if ( $block->isSitewide() && $block->isIndefinite() ) {
				return true;
			}
		}

		return $this->getGloballyLockedUserIds( [ $user ] ) !== [];
	}

	/**
	 * Yields the local blocks of the users, then their global blocks, so a caller can stop before the global query.
	 *
	 * @param UserIdentity[] $users
	 * @return Generator<Block>
	 */
	private function getBlocks( array $users ): Generator {
		$userIds = [];
		foreach ( $users as $user ) {
			$userIds[] = $user->getId();
		}

		yield from $this->blockStore->newListFromConds( [ 'bt_user' => $userIds ] );
		yield from $this->getGlobalBlocks( $users );
	}

	/**
	 * @param UserIdentity[] $users
	 * @return GlobalBlock[]
	 */
	private function getGlobalBlocks( array $users ): array {
		if ( !$this->globalBlockLookup ) {
			return [];
		}

		$centralIdsByName = [];
		foreach ( $users as $user ) {
			$centralIdsByName[$user->getName()] = 0;
		}
		// Unattached names keep the central ID 0, which the global block lookup skips.
		$centralIdsByName = $this->centralIdLookup->lookupAttachedUserNames(
			$centralIdsByName,
			CentralIdLookup::AUDIENCE_RAW
		);

		return $this->globalBlockLookup->getGlobalBlocksForCentralIds( $centralIdsByName );
	}

	/**
	 * Returns the local IDs of the users whose attached global account is locked.
	 *
	 * @param UserIdentity[] $users
	 * @return int[]
	 */
	private function getGloballyLockedUserIds( array $users ): array {
		if ( !$this->globalUserSelectQueryBuilderFactory ) {
			return [];
		}

		$userNames = [];
		foreach ( $users as $user ) {
			$userNames[] = $user->getName();
		}

		$lockedUsers = $this->globalUserSelectQueryBuilderFactory->newGlobalUserSelectQueryBuilder()
			->whereUserNames( $userNames )
			->whereLocked( true )
			->caller( __METHOD__ )
			->fetchLocalUserIdentities();

		$lockedUserIds = [];
		foreach ( $lockedUsers as $lockedUser ) {
			$lockedUserIds[] = $lockedUser->getId();
		}

		return $lockedUserIds;
	}
}
