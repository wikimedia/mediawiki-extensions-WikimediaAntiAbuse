<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\AbuseReview;

use ValueError;

/**
 * Lists the AbuseReview queues of accounts. Each value is the name of the queue.
 */
enum AbuseReviewAccountQueue: string {
	case FLAGGED_ACCOUNTS = 'mw-private-flagged-accounts';

	/** Returns the queue with the given arc_queue_id. */
	public static function fromId( int $id ): self {
		foreach ( self::cases() as $queue ) {
			if ( $queue->getId() === $id ) {
				return $queue;
			}
		}

		throw new ValueError( "Unknown account queue ID: $id" );
	}

	/** Returns the arc_queue_id for this queue. */
	public function getId(): int {
		return match ( $this ) {
			self::FLAGGED_ACCOUNTS => 1,
		};
	}

	/**
	 * Returns the rights that a user needs to see the queue.
	 *
	 * @return string[]
	 */
	public function getViewRights(): array {
		return match ( $this ) {
			// The flag counts include edits on deleted pages.
			self::FLAGGED_ACCOUNTS => [ 'block', 'deletedhistory' ],
		};
	}
}
