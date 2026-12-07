'use strict';

const { flushPromises } = require( 'vue-test-utils' );
const { mountCaseVerdicts } = require( 'ext.wikimediaAntiAbuse/mountCaseVerdicts.js' );

const MARK_NO_FURTHER_ACTION_BUTTON_LABEL =
	'(wikimediaantiabuse-special-abuse-review-action-mark-no-further-action)';

QUnit.module( 'ext.wikimediaAntiAbuse.mountCaseVerdicts', QUnit.newMwEnvironment() );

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
		( button ) => button.getAttribute( 'aria-label' ) === label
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

QUnit.test( 'a recorded verdict shows its chip', async function ( assert ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' )
		.returns( { then: ( onSuccess ) => onSuccess( {} ) } );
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
} );

QUnit.test( 'a handled account row starts with its chip', ( assert ) => {
	const row = makeAccountRow( '{"updated":"20261201000000","isNoFurtherAction":true}' );
	mountCaseVerdicts();

	assert.strictEqual( row.querySelectorAll( 'button' ).length, 0, 'the handled row offers no verdict button' );
	assert.strictEqual(
		row.querySelector( '.cdx-info-chip__text' ).textContent.trim(),
		'(wikimediaantiabuse-special-abuse-review-verdict-chip-no-further-action)',
		'the handled row shows the verdict chip on load'
	);
} );
