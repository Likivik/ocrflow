<template>
	<!--
	  Aggregate rows for one block: a label and a count, nothing else.

	  Contract:
	    props   rows     CategoryRow[] — key, label, count, title, below_bar
	            loading  shows a skeleton instead of rows
	            error    shows the server's message instead of rows
	    events  none — a count is not a file, so a block row has no actions
	    states  loading skeleton · empty (no slot: the parent prints its own
	            sentence) · error card · populated

	  A block row has no fileId and no path on purpose: the day it grows one is
	  the day a drill-down is forgotten and a block is counted as a file.
	-->
	<ul v-if="rows.length" class="ocrflow-panel__counts">
		<li
			v-for="row in rows"
			:key="row.key"
			:class="{ 'is-below-bar': row.below_bar }">
			<NcPopover
				v-if="row.title"
				class="ocrflow-panel__detail"
				:triggers="['hover', 'focus']"
				no-focus-trap
				placement="top"
				boundary=".ocrflow-panel">
				<template #trigger="{ attrs }">
					<button
						type="button"
						class="ocrflow-panel__status ocrflow-panel__status--detail"
						v-bind="attrs">
						{{ t(row.label) }}
					</button>
				</template>
				<div class="ocrflow-panel__tooltip" role="tooltip">
					<p v-for="(line, index) in detailLines(row)" :key="index">{{ line }}</p>
				</div>
			</NcPopover>
			<span v-else class="ocrflow-panel__status">{{ t(row.label) }}</span>
			<span class="ocrflow-panel__count">{{ row.count }}</span>
		</li>
	</ul>
</template>

<script>
import { t as translate } from '@nextcloud/l10n'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import { detailLines as splitDetails } from '../lib/provenance.js'

export default {
	name: 'BlockRows',
	components: { NcPopover },
	props: {
		rows: { type: Array, required: true },
		loading: { type: Boolean, default: false },
		error: { type: String, default: '' },
	},
	methods: {
		t(text, params) {
			return translate('ocrflow', text, params)
		},
		detailLines(row) {
			return splitDetails(row.title)
		},
	},
}
</script>

<style scoped>
.ocrflow-panel__counts{
	list-style: none;
	padding: 0;
	margin: 0;
}

/* Every sub-row is one shape and one indent: the hierarchy is the step in, not
   a second colour scheme. */
.ocrflow-panel__counts li{
	display: flex;
	align-items: baseline;
	justify-content: space-between;
	gap: calc(var(--default-grid-baseline, 4px) * 3);
	box-sizing: border-box;
	padding-block: calc(var(--default-grid-baseline, 4px) * 1);
	padding-inline-start: calc(var(--default-grid-baseline, 4px) * 4);
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}

.ocrflow-panel__detail{
	display: flex;
	flex: 1 1 auto;
	min-width: 0;
}

.ocrflow-panel__status{
	flex: 1 1 auto;
	min-width: 0;
	/* Provenance labels contain long unbroken API and runtime names; let them
	   wrap instead of pushing the count out of the row. */
	overflow-wrap: anywhere;
	/* No text-transform: the labels are sentences ("read it, no text to
	   transcribe") or engine names ("by google 3.16.0"), and capitalising every
	   word turned them into Titles. */
}

/* A row label with more detail under it is a disclosure trigger, but it must
   still read as text, not as a button. */
.ocrflow-panel__status--detail{
	display: block;
	width: 100%;
	padding: 0;
	border: 0;
	background: none;
	color: inherit;
	font: inherit;
	text-align: start;
	cursor: help;
}

.ocrflow-panel__status--detail:focus-visible{
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
	border-radius: var(--border-radius);
}

.ocrflow-panel__count {
	flex: 0 0 auto;
	font-variant-numeric: tabular-nums;
	white-space: nowrap;
}

.ocrflow-panel__tooltip{
	max-width: 22rem;
	padding: calc(var(--default-grid-baseline, 4px) * 2);
	font-size: 0.9em;
	line-height: 1.4;
}

.ocrflow-panel__tooltip p{
	margin: 0;
}

.ocrflow-panel__tooltip p + p{
	margin-top: 2px;
}
</style>
