'use strict';

const { mount } = require( 'vue-test-utils' );
const utils = require( 'ext.wikimediaAntiAbuse/utils.js' );
const FilterDialogUsernameFilter = require( 'ext.wikimediaAntiAbuse/components/FilterDialogUsernameFilter.vue' );
const FilterDialogPageFilter = require( 'ext.wikimediaAntiAbuse/components/FilterDialogPageFilter.vue' );
const FilterDialogRevisionFilter = require( 'ext.wikimediaAntiAbuse/components/FilterDialogRevisionFilter.vue' );

const mounted = [];

QUnit.module( 'ext.wikimediaAntiAbuse.FilterDialog', QUnit.newMwEnvironment( {
	afterEach() {
		// Clear up mounted components to avoid slower tests
		while ( mounted.length ) {
			mounted.pop().unmount();
		}
	}
} ) );

const mountDialog = ( initialFilters ) => {
	const FilterDialog = require( 'ext.wikimediaAntiAbuse/components/FilterDialog.vue' );
	const wrapper = mount( FilterDialog, Object.assign( {
		// $i18n is installed by createMwApp, which mounting the component directly bypasses.
		global: {
			stubs: {
				teleport: true,
				FilterDialogUsernameFilter: {
					name: 'FilterDialogUsernameFilter',
					template: '<div class="mw-wikimediaantiabuse-abuse-review-filter-dialog-username-filter"></div>',
					props: [ 'selectedUsernames' ],
					emits: [ 'update:selected-usernames' ]
				},
				FilterDialogPageFilter: {
					name: 'FilterDialogPageFilter',
					template: '<div class="mw-wikimediaantiabuse-abuse-review-filter-dialog-page-filter"></div>',
					props: [ 'selectedPages' ],
					emits: [ 'update:selected-pages' ]
				},
				FilterDialogRevisionFilter: {
					name: 'FilterDialogRevisionFilter',
					template: '<div class="mw-wikimediaantiabuse-abuse-review-filter-dialog-revision-filter"></div>',
					props: [ 'selectedRevisionIds' ],
					emits: [ 'update:selected-revision-ids' ]
				}
			},
			mocks: { $i18n: ( key, ...params ) => ( { text: () => mw.msg( key, ...params ) } ) }
		},
		props: {
			initialFilters: Object.assign( {
				showFalsePositives: false,
				showHandledRevisions: false,
				showRecentEdits: false,
				recentEditsDelayMinutes: 0,
				username: []
			}, initialFilters )
		}
	} ) );
	mounted.push( wrapper );
	return wrapper;
};

QUnit.test.each( 'Renders correctly when opened', {
	'No filters enabled': {
		initialFilters: {
			showFalsePositives: false,
			showHandledRevisions: false,
			username: [],
			page: [],
			revision: [],
			tab: ''
		}
	},
	'False positives shown': {
		initialFilters: {
			showFalsePositives: true,
			showHandledRevisions: false,
			username: [],
			page: [],
			revision: [],
			tab: ''
		}
	},
	'Handled revisions shown': {
		initialFilters: {
			showFalsePositives: false,
			showHandledRevisions: true,
			username: [],
			page: [],
			revision: [],
			tab: ''
		}
	},
	'Handled revisions and false positives shown': {
		initialFilters: {
			showFalsePositives: true,
			showHandledRevisions: true,
			username: [],
			page: [],
			revision: [],
			tab: ''
		}
	},
	'Username filter set': {
		initialFilters: {
			showFalsePositives: false,
			showHandledRevisions: false,
			username: [ 'Test', 'Test2' ],
			page: [],
			revision: [],
			tab: ''
		}
	},
	'Page filter set': {
		initialFilters: {
			showFalsePositives: false,
			showHandledRevisions: false,
			username: [],
			page: [ 'Page1', 'Page2' ],
			revision: [],
			tab: ''
		}
	},
	'Revision filter set': {
		initialFilters: {
			showFalsePositives: false,
			showHandledRevisions: false,
			username: [],
			page: [],
			revision: [ 123, 321 ],
			tab: ''
		}
	},
	'Include recent edits filter set': {
		initialFilters: {
			showFalsePositives: false,
			showHandledRevisions: false,
			showRecentEdits: true,
			recentEditsDelayMinutes: 10,
			username: [],
			page: [],
			revision: [],
			tab: ''
		}
	}
}, async function ( assert, options ) {
	const updateFiltersStub = this.sandbox.stub( utils, 'updateFiltersOnPage' );

	const wrapper = mountDialog( options.initialFilters );

	const showAdditionalItemsField = wrapper.find(
		'.mw-wikimediaantiabuse-abuse-review-filter-dialog-show-additional-items'
	);

	assert.false(
		wrapper.find( '.mw-wikimediaantiabuse-abuse-review-filter-dialog-show-handled-accounts' ).exists(),
		'Show handled accounts field is not rendered on an edit tab'
	);

	const helpText = showAdditionalItemsField.find( '.cdx-field__help-text' );
	assert.strictEqual(
		helpText.text(),
		'(wikimediaantiabuse-special-abuse-review-filter-show-additional-items-help)',
		'Show additional items field has the expected help text'
	);

	const falsePositivesCheckbox = showAdditionalItemsField.find( 'input[name="filter-show-false-positives"]' );
	assert.strictEqual(
		falsePositivesCheckbox.element.checked,
		options.initialFilters.showFalsePositives,
		'False positives checkbox has correct state'
	);
	assert.strictEqual(
		falsePositivesCheckbox.element.labels.length,
		1,
		'False positives checkbox has a label'
	);
	assert.strictEqual(
		falsePositivesCheckbox.element.labels[ 0 ].textContent,
		'(wikimediaantiabuse-special-abuse-review-show-false-positives)',
		'False positives checkbox has correct label'
	);

	const handledRevisionsCheckbox = showAdditionalItemsField.find( 'input[name="filter-show-handled-revisions"]' );
	assert.strictEqual(
		handledRevisionsCheckbox.element.checked,
		options.initialFilters.showHandledRevisions,
		'Handled revisions checkbox has correct state'
	);
	assert.strictEqual(
		handledRevisionsCheckbox.element.labels.length,
		1,
		'Handled revisions checkbox has a label'
	);
	assert.strictEqual(
		handledRevisionsCheckbox.element.labels[ 0 ].textContent,
		'(wikimediaantiabuse-special-abuse-review-show-handled-revisions)',
		'Handled revisions checkbox has correct label'
	);

	const recentEditsField = wrapper.find(
		'.mw-wikimediaantiabuse-abuse-review-filter-dialog-recent-edits'
	);
	const delayMinutes = options.initialFilters.recentEditsDelayMinutes;
	if ( delayMinutes ) {
		const recentEditsCheckbox = recentEditsField.find( 'input[name="filter-show-recent-edits"]' );
		assert.strictEqual(
			recentEditsCheckbox.element.checked,
			options.initialFilters.showRecentEdits,
			'Recent edits checkbox has correct state'
		);
		assert.strictEqual(
			recentEditsCheckbox.element.labels[ 0 ].textContent,
			`(wikimediaantiabuse-special-abuse-review-show-recent-edits: ${ delayMinutes })`,
			'Recent edits checkbox label names the delay'
		);
		assert.strictEqual(
			recentEditsField.find( '.cdx-field__help-text' ).text(),
			`(wikimediaantiabuse-special-abuse-review-filter-recent-edits-help: ${ delayMinutes })`,
			'Recent edits field has the expected help text'
		);
	} else {
		assert.false(
			recentEditsField.exists(),
			'Recent edits filter is left out when the queue hides nothing'
		);
	}

	const usernameFilter = wrapper.findComponent( FilterDialogUsernameFilter );
	assert.true(
		usernameFilter.exists(),
		'Username filter component is rendered'
	);
	assert.deepEqual(
		usernameFilter.vm.selectedUsernames,
		options.initialFilters.username,
		'Username filter component has the expected initial selected usernames'
	);

	const pageFilter = wrapper.findComponent( FilterDialogPageFilter );
	assert.true(
		pageFilter.exists(),
		'Page filter component is rendered'
	);
	assert.deepEqual(
		pageFilter.vm.selectedPages,
		options.initialFilters.page,
		'Page filter component has the expected initial selected pages'
	);

	const revisionIdFilter = wrapper.findComponent( FilterDialogRevisionFilter );
	assert.true(
		revisionIdFilter.exists(),
		'Revision ID filter component is rendered'
	);
	assert.deepEqual(
		revisionIdFilter.vm.selectedRevisionIds,
		options.initialFilters.revision,
		'Revision ID filter component has the expected initial selected revision IDs'
	);

	const dialogTitle = wrapper.find( '.cdx-dialog__header__title' );
	assert.strictEqual(
		dialogTitle.text(),
		'(wikimediaantiabuse-special-abuse-review-filter-legend)',
		'Dialog has the expected title'
	);

	const dialogSecondaryAction = wrapper.find( '.cdx-dialog__footer__default-action' );
	assert.strictEqual(
		dialogSecondaryAction.text(),
		'(wikimediaantiabuse-special-abuse-review-filter-close)',
		'Dialog has the expected label for the secondary action'
	);

	const dialogPrimaryAction = wrapper.find( '.cdx-dialog__footer__primary-action' );
	assert.strictEqual(
		dialogPrimaryAction.text(),
		'(wikimediaantiabuse-special-abuse-review-filter-submit)',
		'Dialog has the expected label for the primary action'
	);

	assert.true(
		updateFiltersStub.notCalled,
		'updateFiltersOnPage is not called before primary action is clicked'
	);
} );

QUnit.test.each( 'Pressing primary action updates filters', {
	'No filters are applied': {
		filterState: {
			showFalsePositives: false,
			showHandledRevisions: false,
			username: [],
			page: [],
			revision: [],
			tab: ''
		},
		expectedFiltersForUrl: { username: [], page: [], revision: [] }
	},
	'Only false positives checkbox is checked': {
		filterState: {
			showFalsePositives: true,
			showHandledRevisions: false,
			username: [],
			page: [],
			revision: [],
			tab: ''
		},
		expectedFiltersForUrl: { wpShowFalsePositives: 1, username: [], page: [], revision: [] }
	},
	'Only handled revisions checkbox is checked': {
		filterState: {
			showFalsePositives: false,
			showHandledRevisions: true,
			username: [],
			page: [],
			revision: [],
			tab: ''
		},
		expectedFiltersForUrl: { wpShowHandledRevisions: 1, username: [], page: [], revision: [] }
	},
	'Both verdict checkboxes are checked': {
		filterState: {
			showFalsePositives: true,
			showHandledRevisions: true,
			username: [],
			page: [],
			revision: [],
			tab: 'mw-private-test'
		},
		expectedFiltersForUrl: {
			wpShowFalsePositives: 1,
			wpShowHandledRevisions: 1,
			username: [],
			page: [],
			revision: [],
			tab: 'mw-private-test'
		}
	},
	'Usernames filter is set': {
		filterState: {
			showFalsePositives: true,
			showHandledRevisions: true,
			username: [ 'Test', 'Testing' ],
			page: [],
			revision: [],
			tab: ''
		},
		expectedFiltersForUrl: {
			wpShowFalsePositives: 1,
			wpShowHandledRevisions: 1,
			username: [ 'Test', 'Testing' ],
			page: [],
			revision: []
		}
	},
	'Page filter is set': {
		filterState: {
			showFalsePositives: true,
			showHandledRevisions: true,
			username: [],
			page: [ 'Test', 'Testing' ],
			revision: [],
			tab: ''
		},
		expectedFiltersForUrl: {
			wpShowFalsePositives: 1,
			wpShowHandledRevisions: 1,
			username: [],
			page: [ 'Test', 'Testing' ],
			revision: []
		}
	},
	'Revision filter is set': {
		filterState: {
			showFalsePositives: true,
			showHandledRevisions: true,
			username: [],
			page: [],
			revision: [ 123, 12123213 ],
			tab: ''
		},
		expectedFiltersForUrl: {
			wpShowFalsePositives: 1,
			wpShowHandledRevisions: 1,
			username: [],
			page: [],
			revision: [ 123, 12123213 ]
		}
	},
	'Recent edits checkbox is checked': {
		filterState: {
			showFalsePositives: false,
			showHandledRevisions: false,
			showRecentEdits: true,
			recentEditsDelayMinutes: 10,
			username: [],
			page: [],
			revision: [],
			tab: ''
		},
		expectedFiltersForUrl: {
			showRecentEdits: 1,
			username: [],
			page: [],
			revision: []
		}
	},
	'Recent edits filter is not offered when the queue has no delay': {
		filterState: {
			showFalsePositives: false,
			showHandledRevisions: false,
			recentEditsDelayMinutes: 0,
			username: [],
			page: [],
			revision: [],
			tab: ''
		},
		expectedFiltersForUrl: { username: [], page: [], revision: [] }
	}
}, async function ( assert, options ) {
	const updateFiltersStub = this.sandbox.stub( utils, 'updateFiltersOnPage' );

	const wrapper = mountDialog( {
		tab: options.filterState.tab,
		recentEditsDelayMinutes: options.filterState.recentEditsDelayMinutes
	} );

	wrapper.find( 'input[name="filter-show-false-positives"]' ).setValue(
		options.filterState.showFalsePositives
	);
	wrapper.find( 'input[name="filter-show-handled-revisions"]' ).setValue(
		options.filterState.showHandledRevisions
	);
	if ( options.filterState.recentEditsDelayMinutes ) {
		wrapper.find( 'input[name="filter-show-recent-edits"]' ).setValue(
			options.filterState.showRecentEdits
		);
	}

	const usernameFilter = wrapper.findComponent( FilterDialogUsernameFilter );
	usernameFilter.vm.$emit( 'update:selected-usernames', options.filterState.username );
	await wrapper.vm.$nextTick();

	const pageFilter = wrapper.findComponent( FilterDialogPageFilter );
	pageFilter.vm.$emit( 'update:selected-pages', options.filterState.page );
	await wrapper.vm.$nextTick();

	const revisionFilter = wrapper.findComponent( FilterDialogRevisionFilter );
	revisionFilter.vm.$emit( 'update:selected-revision-ids', options.filterState.revision );
	await wrapper.vm.$nextTick();

	const dialogPrimaryAction = wrapper.find( '.cdx-dialog__footer__primary-action' );
	dialogPrimaryAction.trigger( 'click' );

	assert.true(
		updateFiltersStub.calledOnce,
		'updateFiltersOnPage is called once when primary action is clicked'
	);
	assert.deepEqual(
		updateFiltersStub.firstCall.args[ 0 ],
		options.expectedFiltersForUrl,
		'updateFiltersOnPage is called with the expected filters for the URL'
	);
	assert.strictEqual(
		updateFiltersStub.firstCall.args[ 1 ],
		window,
		'updateFiltersOnPage is called with the window object'
	);
} );

const flaggedAccountsTabFilters = {
	showFalsePositives: true,
	showHandledRevisions: true,
	showRecentEdits: true,
	recentEditsDelayMinutes: 10,
	username: [ 'Test', 'Testing' ],
	page: [ 'Test' ],
	revision: [ 123 ],
	tab: 'mw-private-flagged-accounts'
};

QUnit.test( 'Accounts tab shows only user and handled fields', async ( assert ) => {
	const wrapper = mountDialog( flaggedAccountsTabFilters );

	assert.deepEqual(
		wrapper.findComponent( FilterDialogUsernameFilter ).vm.selectedUsernames,
		[ 'Test', 'Testing' ],
		'Username filter component has the expected initial selected usernames'
	);
	const handledAccountsField = wrapper.find(
		'.mw-wikimediaantiabuse-abuse-review-filter-dialog-show-handled-accounts'
	);
	assert.strictEqual(
		handledAccountsField.find( '.cdx-checkbox' ).text(),
		'(wikimediaantiabuse-special-abuse-review-show-handled-accounts)',
		'Show handled accounts checkbox has the accounts label'
	);
	assert.strictEqual(
		handledAccountsField.find( '.cdx-field__help-text' ).text(),
		'(wikimediaantiabuse-special-abuse-review-filter-show-handled-accounts-help)',
		'Show handled accounts field has the accounts help text'
	);
	assert.false(
		wrapper.findComponent( FilterDialogRevisionFilter ).exists(),
		'Revision ID filter component is not rendered'
	);
	assert.false(
		wrapper.findComponent( FilterDialogPageFilter ).exists(),
		'Page filter component is not rendered'
	);
	assert.false(
		wrapper.find( '.mw-wikimediaantiabuse-abuse-review-filter-dialog-show-additional-items' ).exists(),
		'Show additional items field is not rendered'
	);
	assert.false(
		wrapper.find( '.mw-wikimediaantiabuse-abuse-review-filter-dialog-recent-edits' ).exists(),
		'Recent edits field is not rendered'
	);
} );

QUnit.test( 'Accounts tab sends handled accounts when ticked', async function ( assert ) {
	const updateFiltersStub = this.sandbox.stub( utils, 'updateFiltersOnPage' );

	await mountDialog( flaggedAccountsTabFilters ).find( '.cdx-dialog__footer__primary-action' ).trigger( 'click' );

	assert.true(
		updateFiltersStub.calledOnce,
		'updateFiltersOnPage is called once when primary action is clicked'
	);
	assert.deepEqual(
		updateFiltersStub.firstCall.args[ 0 ],
		{ username: [ 'Test', 'Testing' ], tab: 'mw-private-flagged-accounts', wpShowHandledRevisions: 1 },
		'updateFiltersOnPage is called with the expected filters for the URL'
	);
} );

QUnit.test( 'Accounts tab omits handled accounts when unticked', async function ( assert ) {
	const updateFiltersStub = this.sandbox.stub( utils, 'updateFiltersOnPage' );
	const wrapper = mountDialog( flaggedAccountsTabFilters );

	await wrapper.find( 'input[name="filter-show-handled-accounts"]' ).setValue( false );
	await wrapper.find( '.cdx-dialog__footer__primary-action' ).trigger( 'click' );

	assert.true(
		updateFiltersStub.calledOnce,
		'updateFiltersOnPage is called once when primary action is clicked'
	);
	assert.deepEqual(
		updateFiltersStub.firstCall.args[ 0 ],
		{ username: [ 'Test', 'Testing' ], tab: 'mw-private-flagged-accounts' },
		'updateFiltersOnPage is called with the expected filters for the URL'
	);
} );
