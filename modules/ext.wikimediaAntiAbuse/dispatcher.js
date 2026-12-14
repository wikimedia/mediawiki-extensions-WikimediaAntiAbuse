'use strict';

( function () {
	switch ( mw.config.get( 'wgCanonicalSpecialPageName' ) ) {
		case 'AbuseReview': {
			const { mountRevisionVerdicts } = require( './mountRevisionVerdicts.js' );
			const { mountCaseVerdicts } = require( './mountCaseVerdicts.js' );
			const { mountFilterDialog } = require( './mountFilterDialog.js' );
			const { markLoadingTabOnClick } = require( './markLoadingTabOnClick.js' );
			const mount = () => {
				mountRevisionVerdicts();
				mountCaseVerdicts();
				mountFilterDialog();
				markLoadingTabOnClick();
			};
			// This module can run before the queue exists, so mount once the DOM is ready.
			if ( document.readyState === 'loading' ) {
				document.addEventListener( 'DOMContentLoaded', mount );
			} else {
				mount();
			}
			break;
		}
	}
}() );
