<template>
	<cdx-dialog
		v-model:open="open"
		:title="$i18n( 'wikimediaantiabuse-special-abuse-review-filter-legend' ).text()"
		:close-button-label="$i18n(
			'wikimediaantiabuse-special-abuse-review-filter-close'
		).text()"
		:use-close-button="true"
		class="mw-wikimediaantiabuse-abuse-review-filter-dialog"
		:primary-action="primaryAction"
		:default-action="defaultAction"
		@primary="onShowResultsButtonClick"
		@default="onCloseButtonClick"
	>
		<filter-dialog-revision-filter
			v-if="!isFlaggedAccountsTab"
			v-model:selected-revision-ids="selectedRevisionIds"
		>
		</filter-dialog-revision-filter>
		<cdx-field
			v-if="!isFlaggedAccountsTab"
			:is-fieldset="true"
			class="mw-wikimediaantiabuse-abuse-review-filter-dialog-show-additional-items"
		>
			<template #label>
				{{ $i18n(
					'wikimediaantiabuse-special-abuse-review-filter-verdicts-header'
				).text() }}
			</template>
			<cdx-checkbox
				v-model="showHandledRevisionsCheckboxValue"
				name="filter-show-handled-revisions"
			>
				{{ $i18n(
					'wikimediaantiabuse-special-abuse-review-show-handled-revisions'
				).text() }}
			</cdx-checkbox>
			<cdx-checkbox
				v-model="showFalsePositivesCheckboxValue"
				name="filter-show-false-positives"
			>
				{{ $i18n(
					'wikimediaantiabuse-special-abuse-review-show-false-positives'
				).text() }}
			</cdx-checkbox>
			<template #help-text>
				{{ $i18n(
					'wikimediaantiabuse-special-abuse-review-filter-show-additional-items-help'
				).text() }}
			</template>
		</cdx-field>
		<cdx-field
			v-if="isFlaggedAccountsTab"
			:is-fieldset="true"
			class="mw-wikimediaantiabuse-abuse-review-filter-dialog-show-handled-accounts"
		>
			<template #label>
				{{ $i18n(
					'wikimediaantiabuse-special-abuse-review-filter-verdicts-header'
				).text() }}
			</template>
			<cdx-checkbox
				v-model="showHandledRevisionsCheckboxValue"
				name="filter-show-handled-accounts"
			>
				{{ $i18n(
					'wikimediaantiabuse-special-abuse-review-show-handled-accounts'
				).text() }}
			</cdx-checkbox>
			<template #help-text>
				{{ $i18n(
					'wikimediaantiabuse-special-abuse-review-filter-show-handled-accounts-help'
				).text() }}
			</template>
		</cdx-field>
		<cdx-field
			v-if="!isFlaggedAccountsTab && recentEditsDelayMinutes > 0"
			:is-fieldset="true"
			class="mw-wikimediaantiabuse-abuse-review-filter-dialog-recent-edits"
		>
			<template #label>
				{{ $i18n(
					'wikimediaantiabuse-special-abuse-review-filter-recent-edits-header'
				).text() }}
			</template>
			<cdx-checkbox
				v-model="showRecentEditsCheckboxValue"
				name="filter-show-recent-edits"
			>
				{{ $i18n(
					'wikimediaantiabuse-special-abuse-review-show-recent-edits',
					recentEditsDelayMinutes
				).text() }}
			</cdx-checkbox>
			<template #help-text>
				{{ $i18n(
					'wikimediaantiabuse-special-abuse-review-filter-recent-edits-help',
					recentEditsDelayMinutes
				).text() }}
			</template>
		</cdx-field>
		<filter-dialog-username-filter v-model:selected-usernames="selectedUsernames">
		</filter-dialog-username-filter>
		<filter-dialog-page-filter
			v-if="!isFlaggedAccountsTab"
			v-model:selected-pages="selectedPages"
		>
		</filter-dialog-page-filter>
	</cdx-dialog>
</template>

<script>
const { ref } = require( 'vue' ),
	{ CdxDialog, CdxField, CdxCheckbox } = require( './../codex.js' ),
	FilterDialogUsernameFilter = require( './FilterDialogUsernameFilter.vue' ),
	FilterDialogPageFilter = require( './FilterDialogPageFilter.vue' ),
	FilterDialogRevisionFilter = require( './FilterDialogRevisionFilter.vue' ),
	utils = require( './../utils.js' );

// This value must be the same as AbuseReviewAccountQueue::FLAGGED_ACCOUNTS.
const FLAGGED_ACCOUNTS_TAB = 'mw-private-flagged-accounts';

// @vue/component
module.exports = exports = {
	name: 'FilterDialog',
	components: {
		CdxDialog,
		CdxField,
		CdxCheckbox,
		FilterDialogUsernameFilter,
		FilterDialogPageFilter,
		FilterDialogRevisionFilter
	},
	props: {
		/**
		 * A dictionary describing what filters are active on the current page.
		 *
		 * Requires the following keys:
		 *  - showFalsePositives: Boolean. If true, show revisions that have
		 *      been marked as false positives
		 *  - showHandledRevisions: Boolean. If true, show revisions or accounts
		 *      that have been marked as no further action
		 *  - showRecentEdits: Boolean. If true, show the revisions that the
		 *      queue hides because they are recent
		 *  - recentEditsDelayMinutes: Number. The number of minutes for which
		 *      the queue hides a new revision. 0 hides the recent edits filter
		 *  - username: Array of strings. A list of usernames to filter by
		 *  - page: Array of strings. A list of page titles to filter by
		 *  - tab: String. The name of the tab the user is on
		 */
		initialFilters: {
			type: Object,
			required: true
		}
	},
	setup( props ) {
		const open = ref( true );

		const showFalsePositivesCheckboxValue = ref(
			props.initialFilters.showFalsePositives
		);
		const showHandledRevisionsCheckboxValue = ref(
			props.initialFilters.showHandledRevisions
		);
		const showRecentEditsCheckboxValue = ref(
			props.initialFilters.showRecentEdits
		);
		const recentEditsDelayMinutes = props.initialFilters.recentEditsDelayMinutes;
		const selectedUsernames = ref( props.initialFilters.username );
		const selectedPages = ref( props.initialFilters.page );
		const selectedRevisionIds = ref( props.initialFilters.revision );
		const isFlaggedAccountsTab = props.initialFilters.tab === FLAGGED_ACCOUNTS_TAB;

		function onCloseButtonClick() {
			open.value = false;
		}

		/**
		 * Handles a click of the "Show results" button which
		 * causes the page to be reloaded with the selected filters applied
		 */
		function onShowResultsButtonClick() {
			if ( isFlaggedAccountsTab ) {
				const accountFilters = {
					username: selectedUsernames.value,
					tab: FLAGGED_ACCOUNTS_TAB
				};
				if ( showHandledRevisionsCheckboxValue.value ) {
					accountFilters.wpShowHandledRevisions = 1;
				}
				utils.updateFiltersOnPage( accountFilters, window );
				return;
			}

			const filters = {
				username: selectedUsernames.value,
				page: selectedPages.value,
				revision: selectedRevisionIds.value
			};

			if ( showFalsePositivesCheckboxValue.value ) {
				filters.wpShowFalsePositives = 1;
			}

			if ( showHandledRevisionsCheckboxValue.value ) {
				filters.wpShowHandledRevisions = 1;
			}

			if ( recentEditsDelayMinutes > 0 && showRecentEditsCheckboxValue.value ) {
				filters.showRecentEdits = 1;
			}

			if ( props.initialFilters.tab ) {
				filters.tab = props.initialFilters.tab;
			}

			utils.updateFiltersOnPage( filters, window );
		}

		const primaryAction = {
			label: mw.msg( 'wikimediaantiabuse-special-abuse-review-filter-submit' ),
			actionType: 'progressive'
		};

		const defaultAction = {
			label: mw.msg( 'wikimediaantiabuse-special-abuse-review-filter-close' )
		};

		return {
			open,
			primaryAction,
			defaultAction,
			showFalsePositivesCheckboxValue,
			showHandledRevisionsCheckboxValue,
			showRecentEditsCheckboxValue,
			recentEditsDelayMinutes,
			selectedUsernames,
			selectedPages,
			selectedRevisionIds,
			isFlaggedAccountsTab,
			onCloseButtonClick,
			onShowResultsButtonClick
		};
	}
};
</script>
