<template>
	<span class="mw-wikimediaantiabuse-abuse-review-verdicts">
		<template v-if="verdict">
			<cdx-info-chip status="success">
				{{ chipLabel }}
			</cdx-info-chip>

			<cdx-button
				:disabled="busy"
				:title="sendBackTooltip"
				@click="sendBackForReview"
			>
				{{ sendBackLabel }}
			</cdx-button>
		</template>

		<span v-else class="mw-wikimediaantiabuse-abuse-review-verdict-controls">
			<cdx-button
				size="small"
				:disabled="busy"
				:aria-label="buttonLabel"
				:title="buttonLabel"
				@click="markNoFurtherAction"
			>
				<cdx-icon :icon="cdxIconCheck"></cdx-icon>
			</cdx-button>
		</span>

		<cdx-progress-indicator v-if="busy">
			{{ $i18n( 'wikimediaantiabuse-special-abuse-review-action-in-progress' ).text() }}
		</cdx-progress-indicator>

		<!-- HTML derived from message parsed on server-side -->
		<!-- eslint-disable vue/no-v-html -->
		<span
			v-if="attribution"
			class="mw-wikimediaantiabuse-abuse-review-verdict-performer"
			v-html="attribution"
		></span>
		<!-- eslint-enable vue/no-v-html -->
	</span>
</template>

<script>
const { defineComponent, ref } = require( 'vue' );
// CodexModule's codexComponents option injects this synthetic file; requiring
// '@wikimedia/codex' directly only works for a full-library dependency.
const { CdxButton, CdxIcon, CdxInfoChip, CdxProgressIndicator } = require( './../codex.js' );
const { cdxIconCheck } = require( './../icons.json' );
const { markCaseNoFurtherAction, unmarkCaseNoFurtherAction } = require( './../rest.js' );
const { actionErrorMessage } = require( './../utils.js' );

const BUTTON_LABEL = 'wikimediaantiabuse-special-abuse-review-action-mark-no-further-action';
const CHIP_LABEL = 'wikimediaantiabuse-special-abuse-review-verdict-chip-no-further-action';
const SEND_BACK_LABEL = 'wikimediaantiabuse-special-abuse-review-action-send-back-for-review';
const SEND_BACK_TOOLTIP = 'wikimediaantiabuse-special-abuse-review-flagged-accounts-send-back-tooltip';
const FALLBACK_ERROR = 'wikimediaantiabuse-special-abuse-review-flagged-accounts-action-error';

// @vue/component
module.exports = exports = defineComponent( {
	name: 'CaseVerdicts',
	components: { CdxButton, CdxIcon, CdxInfoChip, CdxProgressIndicator },
	props: {
		caseId: { type: Number, required: true },
		updated: { type: String, required: true },
		isNoFurtherAction: { type: Boolean, default: false },
		attributionHtml: { type: String, default: null }
	},
	setup( props ) {
		const busy = ref( false );
		const verdict = ref( props.isNoFurtherAction ? 'noFurtherAction' : null );
		const attribution = ref( props.attributionHtml );
		const updated = ref( props.updated );
		const viewerBylines = mw.config.get( 'wgWikimediaAntiAbuseViewerBylines' ) || {};

		/**
		 * Marks the case with no further action needed.
		 */
		async function markNoFurtherAction() {
			const response = await sendCaseRequest( markCaseNoFurtherAction );
			if ( response ) {
				verdict.value = 'noFurtherAction';
				attribution.value = response.changed ? ( viewerBylines.recorded || null ) : null;
			}
		}

		/**
		 * Sends the case back for review.
		 */
		async function sendBackForReview() {
			const response = await sendCaseRequest( unmarkCaseNoFurtherAction );
			if ( response ) {
				verdict.value = null;
				attribution.value = response.changed ? ( viewerBylines.returned || null ) : null;
			}
		}

		/**
		 * Sends the request for the case unless one is running.
		 *
		 * @param {Function} request The rest.js function that changes the case
		 * @return {Promise<Object|null>} The response, or null if no request ran or it failed
		 */
		async function sendCaseRequest( request ) {
			if ( busy.value ) {
				return null;
			}
			busy.value = true;
			try {
				const response = await request( props.caseId, updated.value );
				// When another reviewer acted first, keep the time the viewer saw.
				if ( response.changed ) {
					updated.value = response.updated;
				}
				return response;
			} catch ( error ) {
				mw.notify( actionErrorMessage( error, FALLBACK_ERROR ), { type: 'error' } );
				return null;
			} finally {
				busy.value = false;
			}
		}

		return {
			busy,
			verdict,
			attribution,
			buttonLabel: mw.msg( BUTTON_LABEL ),
			chipLabel: mw.msg( CHIP_LABEL ),
			sendBackLabel: mw.msg( SEND_BACK_LABEL ),
			sendBackTooltip: mw.msg( SEND_BACK_TOOLTIP ),
			cdxIconCheck,
			markNoFurtherAction,
			sendBackForReview
		};
	}
} );
</script>
