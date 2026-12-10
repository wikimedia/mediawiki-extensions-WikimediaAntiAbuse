'use strict';

const { flushPromises } = require( 'vue-test-utils' );
const { mountCaseVerdicts } = require( 'ext.wikimediaAntiAbuse/mountCaseVerdicts.js' );

const MARK_NO_FURTHER_ACTION_BUTTON_LABEL =
	'(wikimediaantiabuse-special-abuse-review-action-mark-no-further-action)';
const SEND_BACK_BUTTON_LABEL = '(wikimediaantiabuse-special-abuse-review-action-send-back-for-review)';
const PERFORMER = '.mw-wikimediaantiabuse-abuse-review-verdict-performer';
const PRIOR_ATTRIBUTION = 'Recorded by <a href="/wiki/User:PriorReviewer">PriorReviewer</a>';
const RECORDED_ATTRIBUTION = 'Recorded by <a href="/wiki/User:CurrentUser">CurrentUser</a>';
const RETURNED_ATTRIBUTION = 'Returned to review by <a href="/wiki/User:CurrentUser">CurrentUser</a>';

QUnit.module( 'ext.wikimediaAntiAbuse.mountCaseVerdicts', QUnit.newMwEnvironment( {
	beforeEach() {
		mw.config.set(
			'wgWikimediaAntiAbuseViewerBylines',
			{ recorded: RECORDED_ATTRIBUTION, returned: RETURNED_ATTRIBUTION }
		);
	}
} ) );

function makeAccountRow( verdicts = '{"updated":"20261201000000"}' ) {
	const table = document.createElement( 'table' );
	table.innerHTML = '<tbody><tr class="mw-wikimediaantiabuse-abuse-review-row">' +
		'<td class="cdx-table-pager__col--flags">' +
		'<span class="mw-wikimediaantiabuse-abuse-review-row__tags"></span>' +
		'<span class="mw-wikimediaantiabuse-abuse-review-case-verdicts-app" data-case-id="7" ' +
		'data-verdicts=\'' + verdicts + '\'></span>' +
		'</td></tr></tbody>';
	document.getElementById( 'qunit-fixture' ).appendChild( table );
	return table.querySelector( 'tr' );
}

function clickButton( row, label ) {
	const buttons = Array.prototype.filter.call(
		row.querySelectorAll( 'button' ),
		( button ) => button.getAttribute( 'aria-label' ) === label || button.textContent.trim() === label
	);
	if ( buttons.length !== 1 ) {
		throw new Error( 'Expected one "' + label + '" control, found ' + buttons.length );
	}
	buttons[ 0 ].click();
}

QUnit.test( 'an account row sends its one verdict to its case', async function ( assert ) {
	const post = this.sandbox.stub( mw.Rest.prototype, 'post' )
		.returns( { then: ( onSuccess, onFailure ) => onFailure( 'http', {} ) } );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );
	const notify = this.sandbox.stub( mw, 'notify' );

	const row = makeAccountRow();
	mountCaseVerdicts();
	await flushPromises();

	assert.strictEqual( row.querySelectorAll( 'button' ).length, 1, 'the account row offers one verdict button' );
	clickButton( row, MARK_NO_FURTHER_ACTION_BUTTON_LABEL );
	await flushPromises();

	assert.deepEqual(
		post.args,
		[ [ '/wikimediaantiabuse/v0/mark/case/7/no-further-action', { updated: '20261201000000', token: 'token' } ] ],
		'one request goes to the case endpoint, with the update time the page loaded'
	);
	assert.deepEqual(
		notify.args,
		[ [ '(wikimediaantiabuse-special-abuse-review-flagged-accounts-action-error)', { type: 'error' } ] ],
		'a failed request on an account row reports the account error'
	);
} );

QUnit.test.each( 'a verdict shows its chip and, if new, a byline', {
	'the case took the verdict': { changed: true, expectedBylines: [ RECORDED_ATTRIBUTION ] },
	'another reviewer had handled the case first': { changed: false, expectedBylines: [] }
}, async function ( assert, data ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' )
		.returns( { then: ( onSuccess ) => onSuccess( { changed: data.changed } ) } );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );

	const row = makeAccountRow();
	mountCaseVerdicts();
	await flushPromises();
	clickButton( row, MARK_NO_FURTHER_ACTION_BUTTON_LABEL );
	await flushPromises();

	assert.strictEqual(
		row.querySelector( '.cdx-info-chip__text' ).textContent.trim(),
		'(wikimediaantiabuse-special-abuse-review-verdict-chip-no-further-action)',
		'the row shows the verdict in place of the button'
	);
	assert.deepEqual(
		Array.from( row.querySelectorAll( PERFORMER ), ( performer ) => performer.innerHTML ),
		data.expectedBylines,
		'the row names the viewer only when the verdict changed the case'
	);
} );

QUnit.test( 'a failed send back keeps the chip and reviewer', async function ( assert ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' ).returns( { then: ( onSuccess, onFailure ) => onFailure( 'http', {
		xhr: { responseJSON: { messageTranslations: { en: 'This account changed after the page loaded.' } } }
	} ) } );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );
	const notify = this.sandbox.stub( mw, 'notify' );
	const row = makeAccountRow(
		JSON.stringify( { updated: '20261201000000', isNoFurtherAction: true, attributionHtml: PRIOR_ATTRIBUTION } )
	);
	mountCaseVerdicts();

	assert.strictEqual( row.querySelector( 'button[aria-label]' ), null, 'the handled row offers no mark button' );
	assert.strictEqual(
		row.querySelector( 'button' ).title,
		'(wikimediaantiabuse-special-abuse-review-flagged-accounts-send-back-tooltip)',
		'the send back button has the account tooltip'
	);
	clickButton( row, SEND_BACK_BUTTON_LABEL );
	await flushPromises();

	assert.deepEqual(
		notify.args,
		[ [ 'This account changed after the page loaded.', { type: 'error' } ] ],
		'a failed send back shows the server message'
	);
	assert.strictEqual(
		row.querySelector( '.cdx-info-chip__text' ).textContent.trim(),
		'(wikimediaantiabuse-special-abuse-review-verdict-chip-no-further-action)',
		'the row keeps the verdict chip after the failure'
	);
	assert.strictEqual(
		row.querySelector( PERFORMER ).innerHTML,
		PRIOR_ATTRIBUTION,
		'the row keeps the reviewer after the failure'
	);
} );

QUnit.test.each( 'sending a handled row back reopens it', {
	'the case went back': { changed: true, expectedBylines: [ RETURNED_ATTRIBUTION ], nextUpdated: '20261202000000' },
	'another reviewer had sent the case back first': {
		changed: false,
		expectedBylines: [],
		nextUpdated: '20261201000000'
	}
}, async function ( assert, data ) {
	const post = this.sandbox.stub( mw.Rest.prototype, 'post' )
		.returns( { then: ( onSuccess ) => onSuccess( { changed: data.changed, updated: '20261202000000' } ) } );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );

	const row = makeAccountRow(
		JSON.stringify( { updated: '20261201000000', isNoFurtherAction: true, attributionHtml: PRIOR_ATTRIBUTION } )
	);
	mountCaseVerdicts();
	clickButton( row, SEND_BACK_BUTTON_LABEL );
	await flushPromises();

	assert.deepEqual(
		Array.from( row.querySelectorAll( PERFORMER ), ( performer ) => performer.innerHTML ),
		data.expectedBylines,
		'the sent-back row names the viewer only when the send back changed the case'
	);

	clickButton( row, MARK_NO_FURTHER_ACTION_BUTTON_LABEL );
	await flushPromises();

	assert.deepEqual(
		post.args,
		[
			[ '/wikimediaantiabuse/v0/unmark/case/7/no-further-action', { updated: '20261201000000', token: 'token' } ],
			[ '/wikimediaantiabuse/v0/mark/case/7/no-further-action', { updated: data.nextUpdated, token: 'token' } ]
		],
		'the next verdict sends the time of the viewer\'s last change, or the page time when nothing changed'
	);
} );
