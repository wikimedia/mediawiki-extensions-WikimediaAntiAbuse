'use strict';

/**
 * Pick a human-readable message out of a REST error body, falling back to the given message.
 *
 * @param {Object|null} error Parsed REST error body
 * @param {string} fallbackMessageKey Message key to show when the body has no message
 * @return {string}
 */
function actionErrorMessage( error, fallbackMessageKey ) {
	const translations = error && error.messageTranslations;
	if ( translations ) {
		const langs = Object.keys( translations );
		if ( langs.length ) {
			return translations[ mw.config.get( 'wgUserLanguage' ) ] || translations[ langs[ 0 ] ];
		}
	}
	return mw.msg( fallbackMessageKey );
}

/**
 * Updates the filters on the current page by redirecting the user to a view with
 * the provided filters.
 *
 * @param {*} filters A list of filters in a format acceptable for
 *   the params parameter for `mw.util.getUrl`
 * @param {window} win
 */
function updateFiltersOnPage( filters, win ) {
	// Keep the pager state params, except the offset (so the first page is shown again)
	const pagerStateParamsToKeep = [ 'limit', 'sort', 'dir' ];
	const urlParams = new URLSearchParams( win.location.search );

	pagerStateParamsToKeep.forEach( ( param ) => {
		const paramValue = urlParams.get( param );
		if ( paramValue ) {
			filters[ param ] = paramValue;
		}
	} );

	let newUrl = mw.config.get( 'wgServer' );
	newUrl += mw.util.getUrl( mw.config.get( 'wgPageName' ), filters );
	win.location.replace( newUrl );
}

module.exports = { actionErrorMessage, updateFiltersOnPage };
