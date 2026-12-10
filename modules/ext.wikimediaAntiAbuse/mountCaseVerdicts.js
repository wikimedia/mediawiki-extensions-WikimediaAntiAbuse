'use strict';

const Vue = require( 'vue' );
const CaseVerdicts = require( './components/CaseVerdicts.vue' );

const CASE_APP_SELECTOR = '.mw-wikimediaantiabuse-abuse-review-case-verdicts-app';
const CASE_ID_PREFIX = 'mw-wikimediaantiabuse-abuse-review-case-';

/**
 * Mount the "No further action needed" button or chip on each row of the Flagged accounts tab.
 */
function mountCaseVerdicts() {
	const mountPoints = document.querySelectorAll( CASE_APP_SELECTOR );
	Array.prototype.forEach.call( mountPoints, ( mountPoint ) => {
		const caseId = Number( mountPoint.dataset.caseId );
		const { updated, isNoFurtherAction, attributionHtml } =
			JSON.parse( mountPoint.dataset.verdicts );
		const app = Vue.createMwApp(
			CaseVerdicts,
			{ caseId, updated, isNoFurtherAction, attributionHtml }
		);
		app.config.idPrefix = CASE_ID_PREFIX + caseId;
		app.mount( mountPoint );
	} );
}

module.exports = { mountCaseVerdicts };
