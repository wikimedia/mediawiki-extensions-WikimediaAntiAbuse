<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration\Special;

use MediaWiki\Extension\WikimediaAntiAbuse\Tests\Integration\AbuseReviewRevisionTestTrait;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\DOM\Document;
use Wikimedia\Parsoid\DOM\Element;

/**
 * Base class for tests that test {@link SpecialAbuseReview}
 */
abstract class SpecialAbuseReviewTestBase extends SpecialPageTestBase {

	use AbuseReviewRevisionTestTrait;

	/** Each row holds core's diff table, which a plain `tbody tr` would also match. */
	protected const string ROW_SELECTOR = 'tbody tr.mw-wikimediaantiabuse-abuse-review-row';

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			'WikimediaAntiAbuseEnablePersonalInfoTag' => true,
			'WikimediaAntiAbuseEnableLinkSpamTag' => false,
		] );
	}

	/**
	 * Verifies that the filter button is present in the form
	 */
	protected function verifyFilterButtonPresent( Document|Element $htmlAsNode, int $numberOfFiltersApplied ): void {
		$filterButtons = DOMCompat::querySelectorAll(
			$htmlAsNode,
			'.mw-wikimediaantiabuse-abuse-review-filter-button'
		);
		$this->assertGreaterThan(
			0,
			count( $filterButtons ),
			'The filter button should be present in the form'
		);
		foreach ( $filterButtons as $filterButton ) {
			$filterButtonHtml = DOMCompat::getInnerHTML( $filterButton );
			$this->assertStringContainsString(
				'(wikimediaantiabuse-special-abuse-review-filter-open-button)',
				$filterButtonHtml,
				'The filter button should have the correct label'
			);
			$this->assertSelectorMatchesOneElementInNode(
				$filterButton,
				'.mw-wikimediaantiabuse-abuse-review-icon-filter'
			);
			if ( $numberOfFiltersApplied === 0 ) {
				$this->assertStringNotContainsString(
					'mw-wikimediaantiabuse-abuse-review-filter-button-filters-applied-chip',
					$filterButtonHtml
				);
			} else {
				$chip = $this->assertSelectorMatchesOneElementInNode(
					$filterButton,
					'.mw-wikimediaantiabuse-abuse-review-filter-button-filters-applied-chip'
				);
				$chipText = $this->assertSelectorMatchesOneElementInNode(
					$chip,
					'.cdx-info-chip__text'
				);
				$this->assertSame(
					(string)$numberOfFiltersApplied,
					DOMCompat::getInnerHTML( $chipText ),
					'The chip should show the number of filters applied'
				);
			}
		}
	}

	/**
	 * Verifies the structure of the table pager for assertions that are common to all tests
	 */
	protected function commonVerifyTablePager( Document|Element $htmlAsNode, bool $shouldHaveRows ): string {
		$tablePager = $this->assertSelectorMatchesOneElementInNode(
			$htmlAsNode,
			'.cdx-table__table.mw-wikimediaantiabuse-abuse-review-table'
		);
		if ( $shouldHaveRows ) {
			$this->assertTrue(
				DOMCompat::getClassList( $tablePager )->contains(
					'mw-wikimediaantiabuse-abuse-review-table-with-navigation-bar'
				),
				'The table should have the navigation bar class when it has rows'
			);
		}

		$tablePagerCaption = $this->assertSelectorMatchesOneElementInNode( $tablePager, 'caption', true );
		$this->assertStringContainsString(
			'(wikimediaantiabuse-special-abuse-review-caption)',
			$tablePagerCaption
		);

		$headings = DOMCompat::querySelectorAll( $tablePager, 'thead th' );
		$this->assertCount( 4, $headings );
		foreach ( [
			'(wikimediaantiabuse-special-abuse-review-heading-revision)',
			'(wikimediaantiabuse-special-abuse-review-heading-flag)',
			'(wikimediaantiabuse-special-abuse-review-heading-timestamp)',
		] as $index => $expectedHeading ) {
			$this->assertStringContainsString(
				$expectedHeading,
				DOMCompat::getInnerHTML( $headings[$index] )
			);
		}
		$sortButton = $this->assertSelectorMatchesOneElementInNode(
			$tablePager, '.cdx-table__table__sort-button', true
		);
		$this->assertStringContainsString(
			'(wikimediaantiabuse-special-abuse-review-heading-timestamp)',
			$sortButton,
			'only the revision timestamp column should be sortable'
		);

		return DOMCompat::getOuterHTML( $tablePager );
	}

	/**
	 * Returns the row the pager rendered for one revision, to assert on the parts of it a test cares
	 * about.
	 */
	protected function getRowForRevision( Document|Element $node, int $revId ): Element {
		foreach ( DOMCompat::querySelectorAll( $node, self::ROW_SELECTOR ) as $tableRow ) {
			if ( (int)DOMCompat::getAttribute( $tableRow, 'data-rev-id' ) === $revId ) {
				return $tableRow;
			}
		}
		$this->fail( "No row was rendered for revision $revId" );
	}

	protected function getVerdictsPayload( Document|Element $node ): array {
		$mountPoint = $this->assertSelectorMatchesOneElementInNode(
			$node,
			'.mw-wikimediaantiabuse-abuse-review-revision-verdicts-app'
		);

		$payload = json_decode( DOMCompat::getAttribute( $mountPoint, 'data-verdicts' ), true );
		$this->assertIsArray( $payload, 'the mount point carries a decodable payload' );
		return $payload;
	}

	/** @inheritDoc */
	protected function newSpecialPage() {
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'AbuseReview' );
	}
}
