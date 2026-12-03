<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\WikimediaAntiAbuse\Special\Pager;

use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\WikimediaAntiAbuse\Special\Navigation\AbuseReviewPagerNavigationBuilder;
use MediaWiki\Html\Html;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Navigation\CodexPagerNavigationBuilder;
use MediaWiki\Pager\CodexTablePager;
use MediaWiki\Pager\IndexPager;
use stdClass;
use Wikimedia\Codex\Localization\MediaWikiLocalization;
use Wikimedia\Codex\Utility\Codex;

/**
 * Base of the tables on Special:AbuseReview.
 */
abstract class AbuseReviewPager extends CodexTablePager {

	/** @var bool Whether a row has been rendered yet; used to make first row expanded by default */
	private bool $rowRendered = false;

	/** @var true Always default to paging in a descending order */
	public $mDefaultDirection = IndexPager::DIR_DESCENDING;

	public function __construct(
		string $caption,
		IContextSource $context,
		LinkRenderer $linkRenderer,
		private readonly int $numberOfFiltersApplied,
	) {
		parent::__construct( $caption, $context, $linkRenderer );
	}

	/** @inheritDoc */
	protected function getEmptyBody(): string {
		return Html::rawElement(
			'tr',
			[ 'class' => 'cdx-table__table__empty-state' ],
			Html::rawElement(
				'td',
				[
					'class' => 'cdx-table__table__empty-state-content',
					'colspan' => count( $this->getFieldNames() ),
				],
				$this->buildEmptyState()
			)
		);
	}

	private function buildEmptyState(): string {
		$messageKeys = $this->getEmptyStateMessageKeys();
		$mark = Html::element(
			'span',
			[ 'class' => 'mw-wikimediaantiabuse-abuse-review-empty-mark' ]
		);
		$heading = Html::element(
			'strong',
			[],
			$this->msg( $messageKeys['title'] )->text()
		);
		$description = Html::element(
			'div',
			[],
			$this->msg( $messageKeys['description'] )->text()
		);
		$hint = Html::element(
			'div',
			[],
			$this->msg( $messageKeys['hint'] )->text()
		);

		return $mark . $heading . $description . $hint;
	}

	/** @return array{title:string,description:string,hint:string} */
	abstract protected function getEmptyStateMessageKeys(): array;

	/**
	 * A `details` element cannot span table cells, so each expanding row is one spanning cell
	 * with the columns laid out inside the row's `summary`.
	 *
	 * @inheritDoc
	 */
	public function formatRow( $row ): string {
		$this->mCurrentRow = $row;
		$rowContent = $this->buildRowContent( $row );
		if ( $rowContent === null ) {
			return parent::formatRow( $row );
		}

		$fields = array_keys( $this->getFieldNames() );
		$columns = '';
		foreach ( $fields as $field ) {
			$value = $row->$field ?? null;
			$columns .= Html::rawElement(
				'div',
				$this->getCellAttrs( $field, $value ),
				$this->formatValue( $field, $value )
			);
		}

		$detailsAttribs = [ 'class' => 'mw-wikimediaantiabuse-abuse-review-row__details' ];
		if ( !$this->rowRendered || $this->isEveryRowExpanded() ) {
			$detailsAttribs['open'] = '';
		}
		$this->rowRendered = true;

		$details = Html::rawElement(
			'details',
			$detailsAttribs,
			Html::rawElement( 'summary', [], $columns ) . $rowContent
		);

		return Html::rawElement(
			'tr',
			$this->getRowAttrs( $row ),
			Html::rawElement(
				'td',
				[
					'class' => 'mw-wikimediaantiabuse-abuse-review-row__cell',
					'colspan' => count( $fields ),
				],
				$details
			)
		) . "\n";
	}

	/**
	 * Returns whether every row starts expanded, not only the first one.
	 *
	 * @codeCoverageIgnore Merely declarative
	 */
	protected function isEveryRowExpanded(): bool {
		return false;
	}

	/** Returns the HTML that the row shows when it is expanded, or null for a plain row that does not expand. */
	abstract protected function buildRowContent( stdClass $row ): ?string;

	/** Returns whether the table shows the button that opens the filters dialog. */
	protected function isFilterShown(): bool {
		return true;
	}

	protected function buildFlagChip( string $tag, ?int $count = null ): string {
		// Generates:
		// * wikimediaantiabuse-special-abuse-review-flag-chip-mw-private-personal-info
		// * wikimediaantiabuse-special-abuse-review-flag-chip-mw-private-vandalism
		// * wikimediaantiabuse-special-abuse-review-flag-chip-mw-private-link-spam
		$label = $this->msg( 'wikimediaantiabuse-special-abuse-review-flag-chip-' . $tag )->text();
		if ( $count !== null ) {
			$label = $this->msg( 'wikimediaantiabuse-special-abuse-review-flag-count', $label )
				->numParams( $count )
				->text();
		}

		return ( new Codex( new MediaWikiLocalization( $this->getContext() ) ) )
			->infoChip()
			->setStatus( 'notice' )
			->setText( $label )
			->getHtml();
	}

	/** @inheritDoc */
	protected function getRowClass( $row ): string {
		return 'mw-wikimediaantiabuse-abuse-review-row';
	}

	/** @inheritDoc */
	protected function getTableClass(): string {
		$tableClasses = [
			'mw-wikimediaantiabuse-abuse-review-table',
		];
		if ( $this->isNavigationBarShown() ) {
			$tableClasses[] = 'mw-wikimediaantiabuse-abuse-review-table-with-navigation-bar';
		}
		return parent::getTableClass() . ' ' . implode( ' ', $tableClasses );
	}

	/**
	 * Keep the pager bar even when everything fits on one page, so the rows-per-page
	 * control stays available.
	 *
	 * @inheritDoc
	 */
	protected function isNavigationBarShown(): bool {
		return $this->getNumRows() > 0;
	}

	/**
	 * Renders the button used to open the filters dialog, if isFilterShown(), along with the table caption
	 *
	 * @inheritDoc
	 */
	protected function getHeader(): string {
		$tableCaption = Html::element(
			'div',
			[ 'class' => 'cdx-table__header__caption', 'aria-hidden' => 'true' ],
			$this->mCaption
		);

		return Html::rawElement(
			'div',
			[ 'class' => 'cdx-table__header' ],
			$tableCaption . ( $this->isFilterShown() ? $this->getNavigationBuilder()->getFilterButton() : '' )
		);
	}

	protected function createNavigationBuilder(): CodexPagerNavigationBuilder {
		$builder = new AbuseReviewPagerNavigationBuilder(
			$this->getContext(),
			$this->getRequest()->getValues(),
			$this->numberOfFiltersApplied,
			$this->isFilterShown()
		);
		$builder->setNavClass( $this->getNavClass() );

		return $builder;
	}

	public function getNavigationBuilder(): AbuseReviewPagerNavigationBuilder {
		// @phan-suppress-next-line PhanTypeMismatchReturnSuperType
		return parent::getNavigationBuilder();
	}
}
