<!--
  The group bars one facet shows: a label, its count, and — when the rows
  below can be filtered — a tap that narrows the list to that group. Purely
  presentational: the parent owns which facet, which scope and what a tap
  means, because the two cards mean different things by it.
-->
<template>
	<ul class="ocrflow-groupbars">
		<li v-for="row in shown" :key="row.id">
			<component
				:is="clickable ? 'button' : 'div'"
				class="ocrflow-groupbars__bar"
				:class="{ 'is-active': clickable && row.id === activeId }"
				:type="clickable ? 'button' : undefined"
				:aria-pressed="clickable ? (row.id === activeId ? 'true' : 'false') : undefined"
				@click="clickable && $emit('select', row.id === activeId ? null : row.id)">
				<span class="ocrflow-groupbars__label">{{ t(row.label) }}</span>
				<span class="ocrflow-groupbars__count">{{ row.count }}</span>
			</component>
		</li>
	</ul>
</template>

<script>
import { t as translate } from '@nextcloud/l10n'

export default {
	name: 'GroupBars',
	props: {
		// The facet's rows from the server: { id, label, count, children? }.
		rows: { type: Array, required: true },
		// Attention rows can be filtered; processed counts cannot.
		clickable: { type: Boolean, default: false },
		activeId: { type: String, default: null },
		// A zero count is not a finding worth a bar; the card above the
		// expansion already says what the total is.
		hideEmpty: { type: Boolean, default: false },
	},
	emits: ['select'],
	computed: {
		shown() {
			return this.hideEmpty ? this.rows.filter((row) => (Number(row.count) || 0) > 0) : this.rows
		},
	},
	methods: {
		// The real translation function, not a passthrough: the labels come
		// from the server in source language and must go through l10n here,
		// in this component, or every bar renders its English string.
		t(text, params) {
			return translate('ocrflow', text, params)
		},
	},
}
</script>

<style scoped>
.ocrflow-groupbars{
	display:flex;
	flex-direction:column;
	gap:2px;
	margin:4px 0;
	padding:0;
	list-style:none;
}
.ocrflow-groupbars__bar{
	display:flex;
	align-items:center;
	justify-content:space-between;
	gap:8px;
	width:100%;
	padding:6px 10px;
	border:0;
	border-radius:6px;
	background:transparent;
	color:inherit;
	font:inherit;
	text-align:left;
	cursor:default;
}
button.ocrflow-groupbars__bar{
	cursor:pointer;
}
button.ocrflow-groupbars__bar:hover,
button.ocrflow-groupbars__bar.is-active{
	background:var(--color-background-hover, rgba(127,127,127,.15));
}
.ocrflow-groupbars__count{
	font-variant-numeric:tabular-nums;
	opacity:.8;
}
</style>
