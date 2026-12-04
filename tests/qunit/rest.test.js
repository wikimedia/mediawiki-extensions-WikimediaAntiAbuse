'use strict';

const {
	markAsFalsePositive,
	unmarkAsFalsePositive,
	markNoFurtherAction,
	unmarkNoFurtherAction,
	markCaseNoFurtherAction
} = require( 'ext.wikimediaAntiAbuse/rest.js' );

const TAG = 'mw-private-personal-info';

let server;

QUnit.module( 'ext.wikimediaAntiAbuse.rest', QUnit.newMwEnvironment( {
	beforeEach: function () {
		mw.Api.resetTokenCacheForTest();
		this.server = this.sandbox.useFakeServer();
		this.server.respondImmediately = true;
		server = this.server;
	},
	afterEach: function () {
		server.restore();
	}
} ) );

function isTokenRequest( request ) {
	return request.url.includes( 'type=csrf' ) && request.url.includes( 'meta=tokens' );
}

function respondWithToken( request ) {
	request.respond( 200, { 'Content-Type': 'application/json' }, JSON.stringify( {
		query: { tokens: { csrftoken: 'newtoken' } }
	} ) );
}

QUnit.test( 'markAsFalsePositive resolves with the response body on success', async ( assert ) => {
	const body = { revision: 1, tag: TAG, falsePositive: true };
	server.respond( ( request ) => {
		if ( request.url.endsWith( 'wikimediaantiabuse/v0/mark/revision/1/' + TAG + '/false-positive' ) ) {
			assert.strictEqual( request.method, 'POST', 'endpoint is called with POST' );
			assert.deepEqual(
				JSON.parse( request.requestBody ),
				{ token: '+\\', referrer: '' },
				'endpoint is called with token and referrer'
			);
			request.respond( 200, { 'Content-Type': 'application/json' }, JSON.stringify( body ) );
		} else if ( isTokenRequest( request ) ) {
			respondWithToken( request );
		} else {
			assert.true( false, 'Unexpected request to ' + request.url );
		}
	} );

	const data = await markAsFalsePositive( 1, TAG, '' );
	assert.deepEqual( data, body, 'resolves with the response body' );
} );

QUnit.test( 'unmarkAsFalsePositive resolves with the response body on success', async ( assert ) => {
	const body = { revision: 1, tag: TAG, falsePositive: false };
	server.respond( ( request ) => {
		if ( request.url.endsWith( 'wikimediaantiabuse/v0/unmark/revision/1/' + TAG + '/false-positive' ) ) {
			assert.strictEqual( request.method, 'POST', 'endpoint is called with POST' );
			assert.deepEqual(
				JSON.parse( request.requestBody ),
				{ token: '+\\', referrer: 'echo_notification' },
				'endpoint is called with token and referrer'
			);
			request.respond( 200, { 'Content-Type': 'application/json' }, JSON.stringify( body ) );
		} else if ( isTokenRequest( request ) ) {
			respondWithToken( request );
		} else {
			assert.true( false, 'Unexpected request to ' + request.url );
		}
	} );

	const data = await unmarkAsFalsePositive( 1, TAG, 'echo_notification' );
	assert.deepEqual( data, body, 'resolves with the response body' );
} );

QUnit.test( 'markNoFurtherAction resolves with the response body on success', async ( assert ) => {
	const body = { revision: 1, tag: TAG, noFurtherAction: true };
	server.respond( ( request ) => {
		if ( request.url.endsWith( 'wikimediaantiabuse/v0/mark/revision/1/' + TAG + '/no-further-action' ) ) {
			assert.strictEqual( request.method, 'POST', 'endpoint is called with POST' );
			assert.deepEqual(
				JSON.parse( request.requestBody ),
				{ token: '+\\', referrer: 'echo_notification' },
				'endpoint is called with token and referrer'
			);
			request.respond( 200, { 'Content-Type': 'application/json' }, JSON.stringify( body ) );
		} else if ( isTokenRequest( request ) ) {
			respondWithToken( request );
		} else {
			assert.true( false, 'Unexpected request to ' + request.url );
		}
	} );

	const data = await markNoFurtherAction( 1, TAG, 'echo_notification' );
	assert.deepEqual( data, body, 'resolves with the response body' );
} );

QUnit.test( 'unmarkNoFurtherAction resolves with the response body on success', async ( assert ) => {
	const body = { revision: 1, tag: TAG, noFurtherAction: false };
	server.respond( ( request ) => {
		if ( request.url.endsWith( 'wikimediaantiabuse/v0/unmark/revision/1/' + TAG + '/no-further-action' ) ) {
			assert.strictEqual( request.method, 'POST', 'endpoint is called with POST' );
			assert.deepEqual(
				JSON.parse( request.requestBody ),
				{ token: '+\\', referrer: '' },
				'endpoint is called with token and referrer'
			);
			request.respond( 200, { 'Content-Type': 'application/json' }, JSON.stringify( body ) );
		} else if ( isTokenRequest( request ) ) {
			respondWithToken( request );
		} else {
			assert.true( false, 'Unexpected request to ' + request.url );
		}
	} );

	const data = await unmarkNoFurtherAction( 1, TAG, '' );
	assert.deepEqual( data, body, 'resolves with the response body' );
} );

QUnit.test( 'markCaseNoFurtherAction resolves with the response body', async ( assert ) => {
	const body = { updated: '20261202000000' };
	server.respond( ( request ) => {
		if ( request.url.endsWith( 'wikimediaantiabuse/v0/mark/case/5/no-further-action' ) ) {
			assert.strictEqual( request.method, 'POST', 'endpoint is called with POST' );
			assert.deepEqual(
				JSON.parse( request.requestBody ),
				{ token: '+\\', updated: '20261201000000' },
				'endpoint is called with token and the update time'
			);
			request.respond( 200, { 'Content-Type': 'application/json' }, JSON.stringify( body ) );
		} else if ( isTokenRequest( request ) ) {
			respondWithToken( request );
		} else {
			assert.true( false, 'Unexpected request to ' + request.url );
		}
	} );

	const data = await markCaseNoFurtherAction( 5, '20261201000000' );
	assert.deepEqual( data, body, 'resolves with the response body' );
} );

QUnit.test( 'rejects with the parsed error body on a non-token error', async ( assert ) => {
	const error = { errorKey: 'wikimediaantiabuse-api-review-blocked', httpCode: 403 };
	server.respond( ( request ) => {
		if ( request.url.endsWith( 'wikimediaantiabuse/v0/mark/revision/2/' + TAG + '/false-positive' ) ) {
			request.respond( 403, { 'Content-Type': 'application/json' }, JSON.stringify( error ) );
		} else if ( isTokenRequest( request ) ) {
			respondWithToken( request );
		} else {
			assert.true( false, 'Unexpected request to ' + request.url );
		}
	} );

	await assert.rejects(
		markAsFalsePositive( 2, TAG ),
		( err ) => err.errorKey === error.errorKey,
		'rejects with the parsed error body'
	);
} );

QUnit.test( 'retries once with a fresh token on a bad-token error, then succeeds', async ( assert ) => {
	const url = 'wikimediaantiabuse/v0/mark/revision/3/' + TAG + '/false-positive';
	const body = { revision: 3, tag: TAG, falsePositive: true };
	let firstAttempt = true;
	server.respond( ( request ) => {
		if ( request.url.endsWith( url ) ) {
			if ( firstAttempt ) {
				firstAttempt = false;
				request.respond( 403, { 'Content-Type': 'application/json' },
					JSON.stringify( { errorKey: 'rest-badtoken' } ) );
			} else {
				assert.deepEqual(
					JSON.parse( request.requestBody ),
					{ token: 'newtoken', referrer: 'echo_notification' },
					'the retry carries the referrer and the refreshed token'
				);
				request.respond( 200, { 'Content-Type': 'application/json' }, JSON.stringify( body ) );
			}
		} else if ( isTokenRequest( request ) ) {
			respondWithToken( request );
		} else {
			assert.true( false, 'Unexpected request to ' + request.url );
		}
	} );

	const data = await markAsFalsePositive( 3, TAG, 'echo_notification' );
	assert.deepEqual( data, body, 'resolves after the retry' );
	assert.false( firstAttempt, 'the endpoint was retried' );
} );

QUnit.test( 'gives up after one retry when the bad-token error persists', async ( assert ) => {
	const url = 'wikimediaantiabuse/v0/mark/revision/4/' + TAG + '/false-positive';
	let attempts = 0;
	server.respond( ( request ) => {
		if ( request.url.endsWith( url ) ) {
			attempts++;
			request.respond( 403, { 'Content-Type': 'application/json' },
				JSON.stringify( { errorKey: 'rest-badtoken' } ) );
		} else if ( isTokenRequest( request ) ) {
			respondWithToken( request );
		} else {
			assert.true( false, 'Unexpected request to ' + request.url );
		}
	} );

	await assert.rejects(
		markAsFalsePositive( 4, TAG ),
		( err ) => err.errorKey === 'rest-badtoken',
		'rejects with the bad-token error'
	);
	assert.strictEqual( attempts, 2, 'the endpoint was tried exactly twice' );
} );
