'use strict';

const TABS_SELECTOR = '.mw-wikimediaantiabuse-abuse-review-tabs';
const TAB_SELECTOR = '.cdx-tabs__list__item';
const LOADING_TAB_CLASS = 'mw-wikimediaantiabuse-abuse-review-tab--loading';

/**
 * @param {Element} tabList
 * @param {Element|null} loadingTab
 */
function setLoadingTab( tabList, loadingTab ) {
	Array.prototype.forEach.call( tabList.querySelectorAll( TAB_SELECTOR ), ( tab ) => {
		tab.classList.toggle( LOADING_TAB_CLASS, tab === loadingTab );
	} );
}

/**
 * Shows a clicked tab as pressed while the browser loads its page, because the tabs are links.
 */
function markLoadingTabOnClick() {
	const tabList = document.querySelector( TABS_SELECTOR );
	if ( !tabList ) {
		return;
	}

	tabList.addEventListener( 'click', ( event ) => {
		if (
			event.defaultPrevented || event.button !== 0 ||
			event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
		) {
			// The browser opens the link in a new tab or window, or does not follow it.
			return;
		}
		const clickedTab = event.target.closest( TAB_SELECTOR );
		if ( clickedTab ) {
			setLoadingTab( tabList, clickedTab );
		}
	} );

	// The back-forward cache can restore this page with the clicked tab still pressed.
	window.addEventListener( 'pageshow', ( event ) => {
		if ( event.persisted ) {
			setLoadingTab( tabList, null );
		}
	} );
}

module.exports = { markLoadingTabOnClick };
