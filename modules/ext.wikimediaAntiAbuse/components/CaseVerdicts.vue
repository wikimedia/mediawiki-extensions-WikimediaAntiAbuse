<template>
	<span class="mw-wikimediaantiabuse-abuse-review-verdicts">
		<cdx-info-chip v-if="verdict" status="success">
			{{ chipLabel }}
		</cdx-info-chip>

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
const { markCaseNoFurtherAction } = require( './../rest.js' );
const { actionErrorMessage } = require( './../utils.js' );

const BUTTON_LABEL = 'wikimediaantiabuse-special-abuse-review-action-mark-no-further-action';
const CHIP_LABEL = 'wikimediaantiabuse-special-abuse-review-verdict-chip-no-further-action';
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
		const viewerBylines = mw.config.get( 'wgWikimediaAntiAbuseViewerBylines' ) || {};

		const markNoFurtherAction = async () => {
			if ( busy.value ) {
				return;
			}
			busy.value = true;
			try {
				const response = await markCaseNoFurtherAction( props.caseId, props.updated );
				verdict.value = 'noFurtherAction';
				if ( response.changed ) {
					attribution.value = viewerBylines.recorded || null;
				}
			} catch ( error ) {
				mw.notify(
					actionErrorMessage( error, FALLBACK_ERROR ),
					{ type: 'error' }
				);
			} finally {
				busy.value = false;
			}
		};

		return {
			busy,
			verdict,
			attribution,
			buttonLabel: mw.msg( BUTTON_LABEL ),
			chipLabel: mw.msg( CHIP_LABEL ),
			cdxIconCheck,
			markNoFurtherAction
		};
	}
} );
</script>
