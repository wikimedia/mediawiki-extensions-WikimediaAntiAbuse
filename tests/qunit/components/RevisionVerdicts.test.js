'use strict';

const { mount, flushPromises } = require( 'vue-test-utils' );
// Reached by module name: the component requires the synthetic codex.js that only exists
// inside its own CodexModule.
const RevisionVerdicts = require( 'ext.wikimediaAntiAbuse/components/RevisionVerdicts.vue' );

const MARK_FALSE_POSITIVE =
	'(wikimediaantiabuse-special-abuse-review-action-mark-false-positive)';
const MARK_NO_FURTHER_ACTION =
	'(wikimediaantiabuse-special-abuse-review-action-mark-no-further-action)';
const CHIP_FALSE_POSITIVE =
	'(wikimediaantiabuse-special-abuse-review-verdict-chip-false-positive)';
const CHIP_NO_FURTHER_ACTION =
	'(wikimediaantiabuse-special-abuse-review-verdict-chip-no-further-action)';
const SEND_BACK = '(wikimediaantiabuse-special-abuse-review-action-send-back-for-review)';
const SEND_BACK_TOOLTIP =
	'(wikimediaantiabuse-special-abuse-review-action-send-back-for-review-tooltip)';
const PRIOR_ATTRIBUTION =
	'Recorded by <a href="/wiki/User:PriorReviewer">PriorReviewer</a>';
const RECORDED_ATTRIBUTION =
	'Recorded by <a href="/wiki/User:CurrentUser">CurrentUser</a>';
const RETURNED_ATTRIBUTION =
	'Returned to review by <a href="/wiki/User:CurrentUser">CurrentUser</a>';

const mounted = [];

QUnit.module( 'ext.wikimediaAntiAbuse.RevisionVerdicts', QUnit.newMwEnvironment( {
	beforeEach() {
		mw.config.set( 'wgWikimediaAntiAbuseViewerBylines', {
			recorded: RECORDED_ATTRIBUTION,
			returned: RETURNED_ATTRIBUTION
		} );
	},
	afterEach() {
		// Left mounted, wrappers accumulate across the module and eventually wedge the runner.
		while ( mounted.length ) {
			mounted.pop().unmount();
		}
	}
} ) );

/**
 * The details element the component follows. Only the send-back control reads whether
 * the row is open.
 *
 * @param {boolean} open
 * @return {HTMLElement}
 */
function makeDetails( open ) {
	const details = document.createElement( 'details' );
	details.open = open;
	details.appendChild( document.createElement( 'summary' ) );
	document.getElementById( 'qunit-fixture' ).appendChild( details );
	return details;
}

const mountRow = ( given, options ) => {
	const props = Object.assign( {
		revId: 991,
		tag: 'mw-private-personal-info',
		isFalsePositive: false,
		isNoFurtherAction: false,
		handledOutsideAbuseReviewMessage: null,
		referrer: ''
	}, given );
	props.detailsElement = makeDetails( props.isOpen !== false );
	delete props.isOpen;

	const wrapper = mount( RevisionVerdicts, Object.assign( {
		// $i18n is installed by createMwApp, which mounting the component directly bypasses.
		global: { mocks: { $i18n: ( key ) => ( { text: () => mw.msg( key ) } ) } },
		props
	}, options ) );
	mounted.push( wrapper );
	return wrapper;
};

const PROGRESS_INDICATOR = '.cdx-progress-indicator';
const PERFORMER = '.mw-wikimediaantiabuse-abuse-review-verdict-performer';
const CHIP = '.cdx-info-chip';
const CHIP_TEXT = '.cdx-info-chip__text';
const DISABLED_NOTE = '.mw-wikimediaantiabuse-abuse-review-disabled-note';
const REVISION_DELETED_MESSAGE = 'wikimediaantiabuse-special-abuse-review-handled-revision-deleted';
const PAGE_DELETED_MESSAGE = 'wikimediaantiabuse-special-abuse-review-handled-page-deleted';

// The buttons carry an icon rather than a label, so what tells them apart is the name
// they are given for assistive technology.
const buttonWithLabel = ( wrapper, label ) => wrapper.findAll( 'button' )
	.find( ( button ) => button.attributes( 'aria-label' ) === label );

const sendBackButton = ( wrapper ) => wrapper.findAll( 'button' )
	.find( ( button ) => button.text() === SEND_BACK );

// wrapper.findAll() does not reach teleported DOM, so the fixture is searched instead.
const teleportedSendBackButton = () => Array.prototype.find.call(
	document.getElementById( 'qunit-fixture' ).querySelectorAll( 'button' ),
	( button ) => button.textContent.trim() === SEND_BACK
);

// mw.Rest#post rejects jQuery-style with ( code, details ), which a native promise cannot
// express, so stand in a thenable carrying the same contract rest.js is written against.
const restResolving = ( value ) => ( { then: ( onSuccess ) => onSuccess( value ) } );
const restPending = () => ( { then: () => {} } );
const restRejecting = ( code, details ) => ( {
	then: ( onSuccess, onError ) => onError( code, details )
} );

QUnit.test.each( 'both verdicts are offered, as push buttons', {
	'on an open row': { isOpen: true },
	'on a closed row': { isOpen: false }
}, ( assert, props ) => {
	const wrapper = mountRow( props );

	[ MARK_NO_FURTHER_ACTION, MARK_FALSE_POSITIVE ].forEach( ( label ) => {
		const button = buttonWithLabel( wrapper, label );
		assert.notStrictEqual( button, undefined, '"' + label + '" is offered' );
		assert.strictEqual(
			button.attributes( 'aria-pressed' ),
			undefined,
			'"' + label + '" is not announced as a toggle, the chip carrying the state instead'
		);
		assert.false( button.element.disabled, '"' + label + '" is usable' );
	} );
	assert.strictEqual(
		buttonWithLabel( wrapper, MARK_NO_FURTHER_ACTION ).attributes( 'title' ),
		MARK_NO_FURTHER_ACTION,
		'the name is also a tooltip, an icon alone saying nothing on hover'
	);
} );

QUnit.test( 'a request in flight is reported beside the buttons', async function ( assert ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' ).returns( restPending() );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );

	const wrapper = mountRow();
	assert.false( wrapper.find( PROGRESS_INDICATOR ).exists(), 'nothing spinning to begin with' );

	await buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ).trigger( 'click' );
	await flushPromises();

	assert.strictEqual(
		wrapper.findAll( PROGRESS_INDICATOR ).length,
		1,
		'one spinner is shown, not one per control'
	);
	[ MARK_NO_FURTHER_ACTION, MARK_FALSE_POSITIVE ].forEach( ( label ) => {
		assert.true(
			buttonWithLabel( wrapper, label ).element.disabled,
			'"' + label + '" cannot be pressed while the request is in flight'
		);
	} );
} );

QUnit.test.each( 'a revision handled outside AbuseReview cannot be marked, and says why', {
	'Row is for a personal info flagged revision whose text is suppressed': {
		tag: 'mw-private-personal-info',
		message: 'wikimediaantiabuse-special-abuse-review-handled-outside-abuse-review-mw-private-personal-info',
		expectedNote: '(wikimediaantiabuse-special-abuse-review-handled-outside-abuse-review-mw-private-personal-info)'
	},
	'Row is for a vandalism flagged revision whose text is deleted': {
		tag: 'mw-private-vandalism',
		message: 'wikimediaantiabuse-special-abuse-review-handled-revision-deleted',
		expectedNote: '(wikimediaantiabuse-special-abuse-review-handled-revision-deleted)'
	}
}, ( assert, options ) => {
	const wrapper = mountRow( {
		handledOutsideAbuseReviewMessage: options.message,
		tag: options.tag
	} );

	[ MARK_NO_FURTHER_ACTION, MARK_FALSE_POSITIVE ].forEach( ( label ) => {
		const mark = buttonWithLabel( wrapper, label );
		assert.true(
			mark.element.disabled,
			'"' + label + '" is disabled on a revision handled outside AbuseReview'
		);
		assert.strictEqual(
			mark.attributes( 'aria-describedby' ),
			'mw-wikimediaantiabuse-abuse-review-disabled-note-991',
			'"' + label + '" points at the note explaining it'
		);
		assert.strictEqual(
			mark.attributes( 'title' ),
			options.expectedNote,
			'"' + label + '" explains on hover why it is disabled'
		);
	} );
	assert.strictEqual(
		wrapper.find( '.mw-wikimediaantiabuse-abuse-review-disabled-note' ).text(),
		options.expectedNote,
		'the note is shown'
	);
} );

QUnit.test( 'the verdict a row holds shows as a chip', ( assert ) => {
	const wrapper = mountRow( { isNoFurtherAction: true } );

	assert.strictEqual(
		wrapper.find( CHIP_TEXT ).text(),
		CHIP_NO_FURTHER_ACTION,
		'the chip names the verdict the row holds'
	);
	assert.true(
		wrapper.find( CHIP ).classes().includes( 'cdx-info-chip--success' ),
		'the chip carries the no-further-action status'
	);
	assert.strictEqual(
		buttonWithLabel( wrapper, MARK_NO_FURTHER_ACTION ),
		undefined,
		'the mark buttons give way to the chip'
	);
	assert.strictEqual(
		wrapper.attributes( 'data-verdict-held' ),
		'noFurtherAction',
		'the wrapper names the verdict held, which is what the queue steps over'
	);
} );

QUnit.test( 'only a row holding a verdict offers to send it back', ( assert ) => {
	const sendBack = sendBackButton( mountRow( { isFalsePositive: true } ) );

	assert.notStrictEqual(
		sendBack,
		undefined,
		'a row holding a verdict offers to send it back, under its own label'
	);
	assert.strictEqual(
		sendBack.attributes( 'title' ),
		SEND_BACK_TOOLTIP,
		'the send-back control says on hover what sending the row back does'
	);
	assert.false( sendBack.element.disabled, 'the send-back control is usable' );
	assert.strictEqual(
		sendBackButton( mountRow() ),
		undefined,
		'a row holding no verdict offers no way to send it back'
	);
} );

QUnit.test( 'Handled outside AbuseReview blocks recording a verdict, not clearing the one held', ( assert ) => {
	const sendBack = sendBackButton( mountRow( {
		isFalsePositive: true,
		handledOutsideAbuseReviewMessage:
			'wikimediaantiabuse-special-abuse-review-handled-outside-abuse-review-mw-private-personal-info'
	} ) );

	assert.notStrictEqual(
		sendBack,
		undefined,
		'a row handled outside abuse review with a verdict still offers to send it back'
	);
	assert.false(
		sendBack.element.disabled,
		'the send-back control is not usable on a row handled outside abuse review'
	);
} );

QUnit.test( 'marking a false positive replaces the buttons with its chip', async function ( assert ) {
	const post = this.sandbox.stub( mw.Rest.prototype, 'post' )
		.returns( restResolving( {} ) );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );

	const wrapper = mountRow();
	await buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ).trigger( 'click' );
	await flushPromises();

	assert.strictEqual( post.callCount, 1, 'one REST call' );
	assert.strictEqual(
		post.firstCall.args[ 0 ],
		'/wikimediaantiabuse/v0/mark/revision/991/mw-private-personal-info/false-positive',
		'The mark endpoint path is as expected for this revision and tag'
	);
	assert.deepEqual(
		post.firstCall.args[ 1 ],
		{ token: 'token', referrer: '' },
		'The mark endpoint body carries the CSRF token and referrer'
	);
	assert.strictEqual(
		wrapper.find( CHIP_TEXT ).text(),
		CHIP_FALSE_POSITIVE,
		'the verdict just recorded shows as a chip'
	);
	assert.true(
		wrapper.find( CHIP ).classes().includes( 'cdx-info-chip--warning' ),
		'the chip carries the false-positive status'
	);
	assert.strictEqual(
		buttonWithLabel( wrapper, MARK_NO_FURTHER_ACTION ),
		undefined,
		'the mark buttons give way to the chip'
	);
} );

QUnit.test( 'marking as needing no further action uses its own endpoint', async function ( assert ) {
	const post = this.sandbox.stub( mw.Rest.prototype, 'post' )
		.returns( restResolving( {} ) );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );

	const wrapper = mountRow( { referrer: 'echo_notification' } );
	await buttonWithLabel( wrapper, MARK_NO_FURTHER_ACTION ).trigger( 'click' );
	await flushPromises();

	assert.strictEqual(
		post.firstCall.args[ 0 ],
		'/wikimediaantiabuse/v0/mark/revision/991/mw-private-personal-info/no-further-action',
		'the no-further-action mark endpoint is used'
	);
	assert.deepEqual(
		post.firstCall.args[ 1 ],
		{ token: 'token', referrer: 'echo_notification' },
		'The mark endpoint body carries the CSRF token and referrer'
	);
	assert.strictEqual(
		wrapper.find( CHIP_TEXT ).text(),
		CHIP_NO_FURTHER_ACTION,
		'the verdict just recorded shows as a chip'
	);
} );

QUnit.test.each( 'sending a row back unmarks the verdict it holds', {
	'a false positive': {
		props: { isFalsePositive: true },
		path: '/wikimediaantiabuse/v0/unmark/revision/991/mw-private-personal-info/false-positive'
	},
	'no further action': {
		props: { isNoFurtherAction: true },
		path: '/wikimediaantiabuse/v0/unmark/revision/991/mw-private-personal-info/no-further-action'
	}
}, async function ( assert, data ) {
	const post = this.sandbox.stub( mw.Rest.prototype, 'post' )
		.returns( restResolving( {} ) );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );

	const wrapper = mountRow( data.props );
	await sendBackButton( wrapper ).trigger( 'click' );
	await flushPromises();

	assert.strictEqual( post.callCount, 1, 'one REST call' );
	assert.strictEqual(
		post.firstCall.args[ 0 ],
		data.path,
		'the unmark endpoint of the verdict the row held is called'
	);
	assert.false( wrapper.find( CHIP ).exists(), 'the chip goes with the verdict it named' );
	assert.strictEqual(
		wrapper.attributes( 'data-verdict-held' ),
		undefined,
		'the wrapper names no verdict held, so the queue stops stepping over the row'
	);
	[ MARK_NO_FURTHER_ACTION, MARK_FALSE_POSITIVE ].forEach( ( label ) => {
		assert.false(
			buttonWithLabel( wrapper, label ).element.disabled,
			'"' + label + '" is offered again'
		);
	} );
} );

QUnit.test( 'a failed mark leaves the control alone and reports the error', async function ( assert ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' ).returns(
		restRejecting( 'http', { xhr: { responseJSON: {
			messageTranslations: { en: 'You may not do that.' }
		} } } )
	);
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );
	const notify = this.sandbox.stub( mw, 'notify' );

	const wrapper = mountRow();
	await buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ).trigger( 'click' );
	await flushPromises();

	assert.deepEqual(
		notify.firstCall.args,
		[ 'You may not do that.', { type: 'error' } ],
		'the REST message is surfaced'
	);
	assert.notStrictEqual(
		buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ),
		undefined,
		'the row still offers marking, nothing having changed'
	);
	assert.false( wrapper.vm.busy, 'the row is usable again' );
} );

QUnit.test( 'a failed send-back leaves the verdict standing and reports the error', async function ( assert ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' ).returns(
		restRejecting( 'http', { xhr: { responseJSON: {
			messageTranslations: { en: 'You may not do that.' }
		} } } )
	);
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );
	const notify = this.sandbox.stub( mw, 'notify' );

	const wrapper = mountRow( {
		isNoFurtherAction: true,
		attributionHtml: PRIOR_ATTRIBUTION
	} );
	await sendBackButton( wrapper ).trigger( 'click' );
	await flushPromises();

	assert.deepEqual(
		notify.firstCall.args,
		[ 'You may not do that.', { type: 'error' } ],
		'the REST message is surfaced'
	);
	assert.strictEqual(
		wrapper.attributes( 'data-verdict-held' ),
		'noFurtherAction',
		'the wrapper still names the verdict held'
	);
	assert.strictEqual(
		wrapper.find( CHIP_TEXT ).text(),
		CHIP_NO_FURTHER_ACTION,
		'the chip still names the verdict the row holds'
	);
	assert.strictEqual(
		wrapper.find( PERFORMER ).element.innerHTML,
		PRIOR_ATTRIBUTION,
		'the byline of the verdict still held is untouched'
	);
} );

QUnit.test( 'marking reports upwards, since the tag chips live outside the app', async function ( assert ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' ).returns( restResolving( {} ) );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );

	const wrapper = mountRow();
	await buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ).trigger( 'click' );
	await flushPromises();
	assert.deepEqual(
		wrapper.emitted( 'verdict-changed' ),
		[ [ 'falsePositive' ] ],
		'marking reports the new verdict so the row summary can be flipped'
	);
} );

QUnit.test( 'a failed mark reports nothing upwards, the state not having changed', async function ( assert ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' )
		.returns( restRejecting( 'http', { xhr: { responseJSON: {} } } ) );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );
	this.sandbox.stub( mw, 'notify' );

	const wrapper = mountRow();
	await buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ).trigger( 'click' );
	await flushPromises();

	assert.strictEqual(
		wrapper.emitted( 'verdict-changed' ),
		undefined,
		'nothing is reported for a change that did not happen'
	);
} );

QUnit.test.each( 'a refused mark reports the error, asking for the server status only for a conflicting verdict', {
	'a conflicting verdict': {
		errorKey: 'wikimediaantiabuse-api-review-conflicting-verdict',
		expectedStatusOutdated: [ [] ]
	},
	'a revision no longer flagged': {
		errorKey: 'wikimediaantiabuse-api-review-not-flagged',
		expectedStatusOutdated: undefined
	}
}, async function ( assert, data ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' ).returns(
		restRejecting( 'http', { xhr: { responseJSON: {
			errorKey: data.errorKey,
			messageTranslations: { en: 'You may not do that.' }
		} } } )
	);
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );
	const notify = this.sandbox.stub( mw, 'notify' );

	const wrapper = mountRow();
	await buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ).trigger( 'click' );
	await flushPromises();

	assert.deepEqual( notify.args, [ [ 'You may not do that.', { type: 'error' } ] ], 'the refusal is reported once' );
	assert.deepEqual(
		wrapper.emitted( 'status-outdated' ),
		data.expectedStatusOutdated,
		'the status the server holds is asked for only after a conflicting verdict'
	);
} );

QUnit.test( 'the send-back control is rendered among the row\'s other actions', ( assert ) => {
	const actions = document.createElement( 'div' );
	document.getElementById( 'qunit-fixture' ).appendChild( actions );

	const wrapper = mountRow( { isNoFurtherAction: true, actionsElement: actions } );

	assert.strictEqual(
		sendBackButton( wrapper ),
		undefined,
		'the send-back control is not rendered beside the chip'
	);
	const teleported = teleportedSendBackButton();
	assert.true( !!teleported, 'the send-back control is rendered' );
	assert.strictEqual(
		teleported.parentNode,
		actions,
		'the send-back control sits in the row\'s action group'
	);
} );

QUnit.test( 'a click on a button does not reach the row it would open', async function ( assert ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' ).returns( restPending() );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );

	// On the page the app sits inside the summary element that opens the row, which any
	// click reaching it would toggle. This stands in for that ancestor.
	const ancestor = document.createElement( 'div' );
	document.getElementById( 'qunit-fixture' ).appendChild( ancestor );
	let reachedAncestor = 0;
	ancestor.addEventListener( 'click', () => {
		reachedAncestor++;
	} );

	const wrapper = mountRow( {}, { attachTo: ancestor } );
	await buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ).trigger( 'click' );

	assert.strictEqual( reachedAncestor, 0, 'the click stops at the buttons' );
} );

QUnit.test( 'a row holding a verdict names the reviewer who recorded it', ( assert ) => {
	const wrapper = mountRow( {
		isNoFurtherAction: true,
		attributionHtml: PRIOR_ATTRIBUTION
	} );

	assert.strictEqual(
		wrapper.find( PERFORMER ).element.innerHTML,
		PRIOR_ATTRIBUTION,
		'showing the byline the server composed, as the markup it sent'
	);
} );

QUnit.test.each( 'a row names nobody', {
	'holding no verdict': {},
	'holding a verdict predating attribution': { isFalsePositive: true, attributionHtml: null }
}, ( assert, props ) => {
	assert.false( mountRow( props ).find( PERFORMER ).exists(), 'no reviewer is named' );
} );

QUnit.test( 'recording a verdict names the viewer', async function ( assert ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' )
		.returns( restResolving( {} ) );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );

	const wrapper = mountRow();
	await buttonWithLabel( wrapper, MARK_NO_FURTHER_ACTION ).trigger( 'click' );
	await flushPromises();

	assert.strictEqual(
		wrapper.find( PERFORMER ).element.innerHTML,
		RECORDED_ATTRIBUTION,
		'showing the byline the page carries for the viewer'
	);
} );

QUnit.test.each( 'a mark names the viewer only when it changed the revision, asking for the server status otherwise', {
	'the revision took the verdict': {
		changed: true,
		expectedBylines: [ RECORDED_ATTRIBUTION ],
		expectedStatusOutdated: undefined
	},
	'another reviewer had recorded the verdict first': {
		changed: false,
		expectedBylines: [],
		expectedStatusOutdated: [ [] ]
	}
}, async function ( assert, data ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' ).returns( restResolving( { changed: data.changed } ) );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );

	const wrapper = mountRow( { attributionHtml: RETURNED_ATTRIBUTION } );
	await buttonWithLabel( wrapper, MARK_NO_FURTHER_ACTION ).trigger( 'click' );
	await flushPromises();

	assert.deepEqual(
		wrapper.findAll( PERFORMER ).map( ( performer ) => performer.element.innerHTML ),
		data.expectedBylines,
		'the viewer is named only when the mark changed the revision'
	);
	assert.deepEqual(
		wrapper.emitted( 'status-outdated' ),
		data.expectedStatusOutdated,
		'the status the server holds is asked for only when the mark changed nothing'
	);
	assert.deepEqual(
		wrapper.emitted( 'verdict-changed' ),
		[ [ 'noFurtherAction' ] ],
		'the mark is reported upwards whether or not it changed the revision'
	);
} );

QUnit.test( 'a send-back that changed nothing names nobody and asks for the server status', async function ( assert ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' ).returns( restResolving( { changed: false } ) );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );

	const wrapper = mountRow( { isNoFurtherAction: true, attributionHtml: PRIOR_ATTRIBUTION } );
	await sendBackButton( wrapper ).trigger( 'click' );
	await flushPromises();

	assert.false( wrapper.find( PERFORMER ).exists(), 'nobody is named for a send-back that changed nothing' );
	assert.deepEqual( wrapper.emitted( 'status-outdated' ), [ [] ], 'the status the server holds is asked for' );
} );

QUnit.test( 'sending a row back names who sent it back', async function ( assert ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' )
		.returns( restResolving( {} ) );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );

	const wrapper = mountRow( {
		isNoFurtherAction: true,
		attributionHtml: PRIOR_ATTRIBUTION
	} );
	await sendBackButton( wrapper ).trigger( 'click' );
	await flushPromises();

	assert.strictEqual(
		wrapper.find( PERFORMER ).element.innerHTML,
		RETURNED_ATTRIBUTION,
		'the viewer byline replaces the one the verdict had'
	);
} );

QUnit.test( 'a verdict from the server replaces the buttons with its chip and shows its byline', async ( assert ) => {
	const wrapper = mountRow( { attributionHtml: RETURNED_ATTRIBUTION } );

	wrapper.vm.applyStatus(
		{ verdict: 'falsePositive', handledMessage: null, attribution: PRIOR_ATTRIBUTION },
		Date.now()
	);
	await flushPromises();

	assert.strictEqual( wrapper.find( CHIP_TEXT ).text(), CHIP_FALSE_POSITIVE, 'the chip names the verdict the server holds' );
	assert.strictEqual( buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ), undefined, 'the mark buttons give way to the chip' );
	assert.strictEqual(
		wrapper.find( PERFORMER ).element.innerHTML,
		PRIOR_ATTRIBUTION,
		'the byline the server sent names the reviewer behind the verdict'
	);
} );

QUnit.test( 'a handled message from the server disables the buttons with its note, and null enables them', async ( assert ) => {
	const wrapper = mountRow();

	wrapper.vm.applyStatus(
		{ verdict: null, handledMessage: REVISION_DELETED_MESSAGE, attribution: null },
		Date.now()
	);
	await flushPromises();
	assert.true( buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ).element.disabled, 'a revision handled elsewhere cannot be marked' );
	assert.strictEqual(
		wrapper.find( DISABLED_NOTE ).text(),
		'(' + REVISION_DELETED_MESSAGE + ')',
		'the note says why the revision cannot be marked'
	);
	assert.strictEqual(
		wrapper.attributes( 'data-handled-outside-abuse-review' ),
		'',
		'the wrapper is marked as handled, which is what the queue steps over'
	);

	wrapper.vm.applyStatus(
		{ verdict: null, handledMessage: null, attribution: null },
		Date.now()
	);
	await flushPromises();
	assert.false( buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ).element.disabled, 'a revision no longer handled can be marked' );
	assert.false( wrapper.find( DISABLED_NOTE ).exists(), 'no note is shown for a revision no longer handled' );
	assert.strictEqual(
		wrapper.attributes( 'data-handled-outside-abuse-review' ),
		undefined,
		'the wrapper is no longer marked as handled'
	);
} );

QUnit.test.each( 'a status that may predate the verdict given in the row is ignored', {
	'arriving while the verdict request is in flight': { post: restPending(), expectedVerdictHeld: undefined },
	'requested while the verdict request was in flight': {
		post: { then: ( onSuccess ) => setTimeout( onSuccess, 1, {} ) },
		expectedVerdictHeld: 'falsePositive'
	}
}, async function ( assert, data ) {
	const clock = this.sandbox.useFakeTimers();
	this.sandbox.stub( mw.Rest.prototype, 'post' ).returns( data.post );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );
	const wrapper = mountRow();

	await buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ).trigger( 'click' );
	const requestedAt = Date.now();
	await clock.tickAsync( 1 );
	await flushPromises();
	wrapper.vm.applyStatus( { verdict: 'noFurtherAction', handledMessage: null, attribution: null }, requestedAt );
	await flushPromises();

	assert.strictEqual(
		wrapper.attributes( 'data-verdict-held' ),
		data.expectedVerdictHeld,
		'the verdict in the older status is not taken'
	);
} );

QUnit.test( 'a status with the verdict held keeps the reason the revision is handled', async function ( assert ) {
	this.sandbox.stub( mw.Rest.prototype, 'post' ).returns( restResolving( {} ) );
	this.sandbox.stub( mw.Api.prototype, 'getToken' ).returns( Promise.resolve( 'token' ) );
	const wrapper = mountRow( {
		isFalsePositive: true,
		handledOutsideAbuseReviewMessage: REVISION_DELETED_MESSAGE
	} );

	wrapper.vm.applyStatus( { verdict: 'falsePositive', handledMessage: null, attribution: null }, Date.now() );
	await sendBackButton( wrapper ).trigger( 'click' );
	await flushPromises();

	assert.true( buttonWithLabel( wrapper, MARK_FALSE_POSITIVE ).element.disabled, 'the row sent back cannot be marked' );
	assert.strictEqual(
		wrapper.find( DISABLED_NOTE ).text(),
		'(' + REVISION_DELETED_MESSAGE + ')',
		'the row sent back says why it cannot be marked'
	);
} );

QUnit.test.each( 'the byline the server sends replaces the one the row showed', {
	'the verdict held, recorded by a different reviewer': {
		status: { verdict: 'falsePositive', handledMessage: null, attribution: RECORDED_ATTRIBUTION },
		expectedChips: [ CHIP_FALSE_POSITIVE ],
		expectedBylines: [ RECORDED_ATTRIBUTION ],
		expectedButtons: []
	},
	'the verdict sent back for review': {
		status: { verdict: null, handledMessage: null, attribution: RETURNED_ATTRIBUTION },
		expectedChips: [],
		expectedBylines: [ RETURNED_ATTRIBUTION ],
		expectedButtons: [ MARK_NO_FURTHER_ACTION, MARK_FALSE_POSITIVE ]
	},
	'the verdict held, with no byline': {
		status: { verdict: 'falsePositive', handledMessage: null, attribution: null },
		expectedChips: [ CHIP_FALSE_POSITIVE ],
		expectedBylines: [],
		expectedButtons: []
	}
}, async ( assert, data ) => {
	const wrapper = mountRow( { isFalsePositive: true, attributionHtml: PRIOR_ATTRIBUTION } );

	wrapper.vm.applyStatus( data.status, Date.now() );
	await flushPromises();

	assert.deepEqual(
		wrapper.findAll( CHIP_TEXT ).map( ( chip ) => chip.text() ),
		data.expectedChips,
		'the row shows the chip of the verdict the server holds'
	);
	assert.deepEqual(
		wrapper.findAll( PERFORMER ).map( ( performer ) => performer.element.innerHTML ),
		data.expectedBylines,
		'the row shows only the byline the server sent'
	);
	assert.deepEqual(
		wrapper.findAll( 'button[aria-label]' ).map( ( button ) => button.attributes( 'aria-label' ) ),
		data.expectedButtons,
		'the row offers the mark buttons only when the server holds no verdict'
	);
} );

QUnit.test.each( 'a deleted page keeps the verdict shown, and blocks marking a row holding none', {
	'a row holding a verdict': {
		props: { isFalsePositive: true, attributionHtml: PRIOR_ATTRIBUTION },
		expectedChips: [ CHIP_FALSE_POSITIVE ],
		expectedBylines: [ PRIOR_ATTRIBUTION ],
		expectedDisabled: [],
		expectedNotes: []
	},
	'a row holding no verdict': {
		props: {},
		expectedChips: [],
		expectedBylines: [],
		expectedDisabled: [ MARK_NO_FURTHER_ACTION, MARK_FALSE_POSITIVE ],
		expectedNotes: [ '(' + PAGE_DELETED_MESSAGE + ')' ]
	}
}, async ( assert, data ) => {
	const wrapper = mountRow( data.props );

	wrapper.vm.showPageDeleted( PAGE_DELETED_MESSAGE, Date.now() );
	await flushPromises();

	assert.deepEqual(
		wrapper.findAll( CHIP_TEXT ).map( ( chip ) => chip.text() ),
		data.expectedChips,
		'the row keeps the chip it showed'
	);
	assert.deepEqual(
		wrapper.findAll( PERFORMER ).map( ( performer ) => performer.element.innerHTML ),
		data.expectedBylines,
		'the row keeps the byline it showed'
	);
	assert.deepEqual(
		wrapper.findAll( 'button:disabled' ).map( ( button ) => button.attributes( 'aria-label' ) ),
		data.expectedDisabled,
		'only a row holding no verdict has its mark buttons disabled'
	);
	assert.deepEqual(
		wrapper.findAll( DISABLED_NOTE ).map( ( note ) => note.text() ),
		data.expectedNotes,
		'only a row holding no verdict notes why it cannot be marked'
	);
} );
