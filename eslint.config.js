'use strict';

const { defineConfig, globalIgnores } = require( 'eslint/config' );
const wikimedia = require( 'eslint-config-wikimedia/flat' );

module.exports = defineConfig( [
	globalIgnores( [
		// Build
		'vendor/',

		// Language files written automatically by TranslateWiki
		'**/i18n/**/*.json',
		'!**/i18n/**/en.json',
		'!**/i18n/**/qqq.json'
	] ),

	// eslint.config.js
	{
		files: [ 'eslint.config.js' ],
		extends: [ wikimedia( 'server' ) ]
	},

	// Code which runs in MediaWiki
	{
		ignores: [ 'eslint.config.js', 'tests/qunit/**' ],
		extends: [ wikimedia( 'client', 'mediawiki' ) ]
	},

	// QUnit tests
	{
		files: [ 'tests/qunit/**' ],
		extends: [ wikimedia( 'mediawiki/qunit' ) ]
	}
] );
