<template>
	<div class="ocrflow-panel">

		<div v-if="!engineConfigured" class="ocrflow-panel__notice">
			<NcNoteCard type="warning">
				{{ t('OCR is not configured on this instance yet, so nothing is queued. Ask an administrator to choose an engine.') }}
			</NcNoteCard>
		</div>

		<div v-if="error" class="ocrflow-panel__error">
			<NcNoteCard type="error">
				{{ error }}
			</NcNoteCard>
		</div>

				<!-- Collapsed by default: the worklist can be hundreds of rows, and a
		     person opening their settings is usually here for the queue
		     numbers, not to scroll past every file. The count is the server's
		     own total, not the length of the page we happen to hold. -->
		<h3 class="ocrflow-panel__heading">
			<button
				type="button"
				class="ocrflow-panel__heading--toggle"
				aria-controls="ocrflow-panel-attention"
				:aria-expanded="attentionOpen ? 'true' : 'false'"
				@click="attentionOpen = !attentionOpen">
				<span class="ocrflow-panel__heading-text">{{ t('Your files that need attention') }}</span>
				<span v-if="mineLoaded" class="ocrflow-panel__heading-count">{{ mineTotal }}</span>
				<span class="ocrflow-panel__chevron" :class="{ 'is-open': attentionOpen }" aria-hidden="true" />
			</button>
		</h3>
		<!-- A failed load is not something to hide behind a collapsed section. -->
		<NcNoteCard v-if="mineLoadError" type="error">
			{{ t('Could not read your files: {reason}', { reason: mineLoadError }) }}
		</NcNoteCard>
		<div v-if="attentionOpen" id="ocrflow-panel-attention" class="ocrflow-panel__attention">
			<p v-if="!mineLoaded" class="ocrflow-panel__empty">
				{{ t('Reading your files…') }}
			</p>
			<!-- Two different nothings: an empty worklist is good news, an empty
			     filter is not the same answer and must not be dressed as one. -->
			<p v-else-if="!mineRows.length" class="ocrflow-panel__empty">
				{{ mineFiltered ? t('No files match this filter.') : t('Nothing of yours needs attention.') }}
			</p>
			<template v-else>
				<div class="ocrflow-panel__filters">
					<div class="ocrflow-panel__chips" role="group" :aria-label="t('Filter by problem')">
						<NcButton
							v-for="chip in filterChips"
							:key="chip.id"
							:pressed="activeFilter === chip.id"
							variant="tertiary"
							@click="activeFilter = chip.id">
							{{ chip.label }} ({{ chip.count }})
						</NcButton>
					</div>
					<NcTextField
						v-model="pathQuery"
						class="ocrflow-panel__search"
						:label="t('Search by path')"
						placeholder="Scans/2026" />
				</div>

				<!-- The groupings the detailed view used to own, one card at a
				     time. A group bar here is a filter: tap it and the list
				     below keeps only that group's files. The Reader facet is
				     absent on purpose — a failed row never recorded a reader,
				     so its bars could not filter anything. -->
				<div class="ocrflow-panel__groupby">
					<label class="ocrflow-panel__group">
						<span>{{ t('Group by') }}</span>
						<select v-model="attentionGroupBy">
							<option v-for="option in attentionFacets" :key="option.id" :value="option.id">
								{{ option.label }}
							</option>
						</select>
					</label>
					<GroupBars
						:rows="attentionGroupRows"
						clickable
						:active-id="attentionGroup"
						hide-empty
						@select="attentionGroup = $event" />
				</div>

				<div class="ocrflow-panel__list-head">
					<NcCheckboxRadioSwitch
						type="checkbox"
						:checked="allVisibleSelected"
						@update:checked="toggleAllVisible">
						{{ t('Select all shown ({count})', { count: visibleRows.length }) }}
					</NcCheckboxRadioSwitch>
					<span class="ocrflow-panel__list-count">
						{{ t('{shown} of {total} shown', { shown: mineRows.length, total: mineTotal }) }}
					</span>
				</div>

				<!-- Action feedback belongs next to the rows it is about. The
				     list can be long; a message below it is a message the
				     person who pressed the row button never sees. -->
				<div v-if="mineError || mineMessage" class="ocrflow-panel__mine-feedback" role="status">
					<NcNoteCard v-if="mineError" type="error">
						{{ t('Could not complete that action: {reason}', { reason: mineError }) }}
					</NcNoteCard>
					<p v-else class="ocrflow-panel__result">{{ mineMessage }}</p>
				</div>

				<!-- The tabs and the select-all bar are the controls for the list,
				     so they stay put; the rows scroll under them. -->
				<div class="ocrflow-panel__mine-scroll">
				<p v-if="!visibleRows.length" class="ocrflow-panel__empty">
					{{ t('No files match this filter.') }}
					<NcButton variant="tertiary" @click="clearFilters">
						{{ t('Show all') }}
					</NcButton>
				</p>
				<FileRows
					v-else
					:rows="visibleRows"
					:selection="selected"
					:retrying="retrying"
					:busy="mineBusy"
					@retry="retry"
					@delete="askDeleteRow"
					@select="setSelected" />
				</div>

				<!-- Sticky, because the selection is about rows that may have
				     scrolled away: the bar says how many and what will happen. -->
				<div v-if="selectedCount" class="ocrflow-panel__bulk">
					<span class="ocrflow-panel__bulk-count">
						{{ t('{count} selected', { count: selectedCount }) }}
					</span>
					<NcButton
						v-if="selectedRetryableCount"
						:disabled="mineBusy"
						@click="bulkRetry">
						{{ t('Retry {count}', { count: selectedRetryableCount }) }}
					</NcButton>
					<NcButton variant="error" :disabled="mineBusy" @click="askDeleteSelected">
						{{ t('Delete {count}', { count: selectedCount }) }}
					</NcButton>
				</div>
				<!-- Paging, not truncation: the rows past the first page used to
				     be unreachable — a list with no door past row 50 hides its
				     own work. -->
				<div v-if="mineNextOffset !== null" class="ocrflow-panel__more">
					<NcButton variant="tertiary" :disabled="mineBusy" @click="loadMore">
						{{ t('Show more') }}
					</NcButton>
				</div>
			</template>
		</div>

		<NcDialog
			v-if="deleteTarget"
			:name="t('Move to trash?')"
			:message="deleteMessage"
			:buttons="deleteButtons"
			@closing="deleteTarget = null" />

		<section class="ocrflow-panel__summary" aria-label="Library summary">
			<div class="ocrflow-panel__summary-card ocrflow-panel__summary-card--error">
				<span class="ocrflow-panel__summary-count">{{ summary.attention }}</span>
				<span class="ocrflow-panel__summary-label">{{ t('Needs attention') }}</span>
			</div>
			<div class="ocrflow-panel__summary-card">
				<span class="ocrflow-panel__summary-count">{{ summary.not_processed }}</span>
				<span class="ocrflow-panel__summary-label">{{ t('Not processed yet') }}</span>
			</div>
			<!-- The Processed card is a door now: the detailed view's groupings
			     live under it, scoped to the successful set by the server. -->
			<button
				type="button"
				class="ocrflow-panel__summary-card ocrflow-panel__summary-card--toggle"
				aria-controls="ocrflow-panel-processed"
				:aria-expanded="processedOpen ? 'true' : 'false'"
				@click="toggleProcessed">
				<span class="ocrflow-panel__summary-count">{{ summary.processed }}</span>
				<span class="ocrflow-panel__summary-label">{{ t('Processed') }}</span>
				<span class="ocrflow-panel__chevron" :class="{ 'is-open': processedOpen }" aria-hidden="true" />
			</button>
		</section>

		<div v-if="processedOpen" id="ocrflow-panel-processed" class="ocrflow-panel__processed">
			<p v-if="processedLoading" class="ocrflow-panel__empty">
				{{ t('Reading your files…') }}
			</p>
			<p v-else-if="!processedGroupRows.length" class="ocrflow-panel__empty">
				{{ t('Nothing has been processed yet.') }}
			</p>
			<template v-else>
				<label class="ocrflow-panel__group">
					<span>{{ t('Group by') }}</span>
					<select v-model="processedGroupBy">
						<option v-for="option in groupOptions" :key="option.id" :value="option.id">
							{{ option.label }}
						</option>
					</select>
				</label>
				<!-- Counts, not rows: this panel is the truth about the files,
				     and browsing the files themselves is the Files app's job. -->
				<GroupBars :rows="processedGroupRows" hide-empty />
			</template>
		</div>

		<h3 class="ocrflow-panel__heading">
			{{ t('Queue') }}
		</h3>
		<p v-if="queueNote" class="ocrflow-panel__hint">{{ queueNote }}</p>
		<!-- The simple view: eight blocks, each with the rows that add up to it.
	     Everything comes from the server as-is — the panel never decides what
	     a number means. -->
		<section
			v-for="block in visibleBlocks"
			:key="block.id"
			:class="['ocrflow-panel__block', block.id === 'error' ? 'ocrflow-panel__block--error' : '']">
			<h4
				class="ocrflow-panel__block-heading"
				:title="block.id === 'produced' ? t('PDFs built from images by OcrFlow. Each was read by OCR afterwards; the latest job is a skip because the file did not change.') : undefined">
				{{ t(block.label) }}
				<span class="ocrflow-panel__count">{{ block.count }}</span>
			</h4>
			<BlockRows :rows="block.rows" />
			<!-- The one block a person can act on in bulk. Everything else is
			     either already done or needs a single file's attention. -->
			<template v-if="block.id === 'not_processed'">
				<p v-if="block.count === 0" class="ocrflow-panel__hint">
					{{ t('Nothing left to process.') }}
				</p>
				<form v-else class="ocrflow-panel__process" @submit.prevent="processAll">
					<NcTextField
						v-model="batchSize"
						class="ocrflow-panel__batch"
						type="number"
						:label="t('Files to process')"
						:min="1"
						:max="processFieldMax"
						:disabled="processing"
						@update:model-value="rememberBatchSize" />
					<NcButton
						type="primary"
						:disabled="processDisabled"
						:title="processReason"
						@click="processAll">
						{{ processing ? t('Queueing…') : processLabel }}
					</NcButton>
				</form>
				<p v-if="block.count > 0" class="ocrflow-panel__hint">
					{{ processEstimate }}
				</p>
				<p v-if="processMessage" class="ocrflow-panel__hint">
					{{ processMessage }}
				</p>
			</template>
		</section>

		<p v-if="!blocks.length" class="ocrflow-panel__empty">
			{{ t('Nothing has been queued yet.') }}
		</p>

		<p v-if="blocks.length" class="ocrflow-panel__hint">
			{{ t('Live files only. Trash and deleted files are excluded.') }}
		</p>

		<h3 class="ocrflow-panel__heading">
			{{ t('Scan a folder') }}
		</h3>
		<form class="ocrflow-panel__form" @submit.prevent="scan">
			<NcTextField
				v-model="folder"
				:label="t('Folder path, relative to your files')"
				placeholder="Scans/2026"
				:disabled="busy" />
			<NcButton type="primary" :disabled="busy || folder.trim() === ''" @click="scan">
				{{ busy ? t('Queueing…') : t('Scan') }}
			</NcButton>
		</form>
		<p v-if="lastScan" class="ocrflow-panel__result">
			{{ lastScan }}
		</p>

		<h3 class="ocrflow-panel__heading">
			{{ t('Automatic OCR') }}
		</h3>
		<p class="ocrflow-panel__intro">
			{{ t('Uploads are processed automatically. Turn this off if you do not want your files sent for OCR.') }}
		</p>
		<NcCheckboxRadioSwitch
			type="switch"
			:checked="autoOcrEnabled"
			:disabled="busy"
			@update:checked="setAutoOcrEnabled">
			{{ t('Process my uploads automatically') }}
		</NcCheckboxRadioSwitch>

		<div class="ocrflow-panel__actions">
			<NcButton :disabled="busy" @click="refresh">
				{{ t('Refresh') }}
			</NcButton>
			<span v-if="updatedAt" class="ocrflow-panel__updated">
				{{ t('Updated {time}', { time: updatedAt }) }}
			</span>
		</div>
	</div>
</template>

<script>
import { groupOfRow, mergePages, nextOffset, pageQuery, queueNote, rowKey } from './lib/worklist.js'
import axios from '@nextcloud/axios'
import { t as translate } from '@nextcloud/l10n'
import BlockRows from './components/BlockRows.vue'
import FileRows from './components/FileRows.vue'
import GroupBars from './components/GroupBars.vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'

const BASE = '/ocs/v2.php/apps/ocrflow/api/v1'

// The filter chips are a READING of the reason_code, not a second source of
// truth: every bucket below names codes the server already decided on, so a
// file cannot appear under "Damaged" here and under something else in the
// admin worklist. A code nobody mapped falls into "Failed" only if it is an
// error, and into nothing at all otherwise.
const BUCKETS = [
	{ id: 'all', label: 'All' },
	{ id: 'damaged', label: 'Damaged' },
	{ id: 'empty', label: 'Empty' },
	{ id: 'failed', label: 'Failed' },
	{ id: 'decide', label: 'To decide' },
]

export default {
	name: 'OcrFlowPanel',
	components: { BlockRows, FileRows, GroupBars, NcButton, NcCheckboxRadioSwitch, NcDialog, NcNoteCard, NcTextField },
	data() {
		return {
			pollTimer: null,
			counts: {},
			blocks: [],
			summary: { attention: 0, not_processed: 0, processed: 0 },
			views: { outcome: [], how: [], source: [], folder: [], engine: [] },
			// Scoped groupings, fetched when a card first opens: the Processed
			// card must not show error rows, the attention card must not show
			// successes — the server owns that split, the panel only renders it.
			scopedViews: {},
			processedOpen: false,
			processedLoading: false,
			processedGroupBy: 'outcome',
			attentionGroupBy: 'outcome',
			attentionGroup: null,
			folder: '',
			busy: false,
			error: '',
			lastScan: '',
			updatedAt: '',
			engine: '',
			engineConfigured: true,
			autoOcrEnabled: true,
			// The caller's own rows — separate state from the instance-wide
			// counts above, because "3 errors on this instance" and "2 of them
			// are mine" are different answers and must not be confused.
			// The button's numbers, straight from the report: what it may take,
			// what is left of the day, and what this account's history says.
			processInfo: {
				batch_size: 25,
				max_files: 200,
				// Pages spent today, from the journal: the money is booked per
				// run at claim, so this is the day's real number, not a count
				// of button presses.
				daily_units: 0,
				daily_cap_pages: 2000,
				estimate: { avg_pages: null, samples: 0, per_minute: null },
			},
			batchSize: 25,
			processing: false,
			processMessage: '',
			batchSaveTimer: null,
			batchLoaded: false,
			mineRows: [],
			// The server's total and chip counts: every number on the section
			// comes from one server answer, never from counting the page.
			mineTotal: 0,
			mineCounts: { all: 0, needs_fix: 0, redo: 0 },
			mineNextOffset: null,
			searchTimer: null,
			mineLoaded: false,
			mineError: '',
			mineLoadError: '',
			mineBusy: false,
			mineMessage: '',
			retrying: '',
			// The chip and the search ride to the server (bucket, q): a filter
			// over loaded rows would count a page while the heading counts the
			// world. Collapsed by default; the heading still shows the count.
			attentionOpen: false,
			activeFilter: 'all',
			pathQuery: '',
			// Selection is by row key (origin + id), because a job id and a
			// ledger row id share a number space and must not alias.
			selected: [],
			// The rows awaiting the trash confirmation, or null.
			deleteTarget: null,
		}
	},
	computed: {
		visibleBlocks() {
			return this.blocks
		},
		groupOptions() {
			return [
				{ id: 'outcome', label: this.t('Outcome') },
				{ id: 'how', label: this.t('How it was handled') },
				{ id: 'source', label: this.t('Source') },
				{ id: 'folder', label: this.t('Folder') },
				{ id: 'engine', label: this.t('Reader') },
			]
		},
		attentionFacets() {
			// A failed row never recorded a reader, so Reader bars could not
			// filter the rows beneath them — the facet would be a lie.
			return this.groupOptions.filter((option) => option.id !== 'engine')
		},
		attentionGroupRows() {
			const rows = this.scopedViews.attention?.[this.attentionGroupBy] ?? []
			return rows.filter((row) => (Number(row.count) || 0) > 0)
		},
		processedGroupRows() {
			const rows = this.scopedViews.processed?.[this.processedGroupBy] ?? []
			return rows.filter((row) => (Number(row.count) || 0) > 0)
		},
		queueTotal() {
			return (Number(this.counts?.queued) || 0) + (Number(this.counts?.claimed) || 0)
		},
		queueNote() {
			return queueNote(this.queueTotal, Number(this.summary?.attention) || 0, this.t.bind(this))
		},
		// Whatever the queue reports, rendered as-is: hardcoding the status list
		// here would silently drop a new state ("claimed" was added that way).
		filterChips() {
			return BUCKETS.map((bucket) => ({
				...bucket,
				label: this.t(bucket.label),
				// The server's counts, over the world — not over the page.
				count: Number(this.mineCounts?.[bucket.id]) || 0,
			}))
		},
		mineFiltered() {
			return this.activeFilter !== 'all' || this.pathQuery.trim() !== ''
		},
		visibleRows() {
			// The chips and the search narrow what the server sends; the group
			// bars narrow what is shown of it. When a group is active, rows the
			// facet cannot place (an unknown reader, say) stay hidden — a
			// filter that shows unfiltered rows is not a filter.
			if (this.attentionGroup === null) {
				return this.mineRows
			}
			return this.mineRows.filter(
				(row) => groupOfRow(row, this.attentionGroupBy) === this.attentionGroup,
			)
		},
		selectedRows() {
			return this.mineRows.filter((row) => this.selected.includes(this.rowKey(row)))
		},
		selectedCount() {
			return this.selectedRows.length
		},
		selectedRetryableCount() {
			return this.selectedRows.filter((row) => row.retryable).length
		},
		allVisibleSelected() {
			return this.visibleRows.length > 0
				&& this.visibleRows.every((row) => this.selected.includes(this.rowKey(row)))
		},
		deleteMessage() {
			const rows = this.deleteTarget ?? []
			if (rows.length === 1) {
				return this.t('“{name}” moves to your trash. You can restore it for about 30 days.', { name: this.shortPath(rows[0].path) })
			}
			return this.t('{count} files move to your trash. You can restore them for about 30 days.', { count: rows.length })
		},
		deleteButtons() {
			return [
				{
					label: this.t('Cancel'),
					callback: () => {
						this.deleteTarget = null
					},
				},
				{
					label: this.t('Move to trash'),
					variant: 'error',
					callback: () => {
						this.confirmDelete()
					},
				},
			]
		},
		processCount() {
			const block = this.blocks.find((b) => b.id === 'not_processed')
			return block ? Number(block.count) : 0
		},
		processEffective() {
			return Math.max(0, Math.min(Number(this.batchSize) || 0, this.processCount))
		},
		// The field's ceiling: never more than "Not processed yet", never more
		// than the daily cap. A field that says 25 when ten are left is a label
		// that lies about what the click will do.
		processFieldMax() {
			const count = Math.max(1, this.processCount)
			const cap = Number(this.processInfo.max_files) || count
			return Math.max(1, Math.min(count, cap))
		},
		processLabel() {
			const n = this.processEffective
			return n === 1 ? this.t('Process 1 file') : this.t('Process {count} files', { count: n })
		},
		processDisabled() {
		// The day's cap does NOT disable this button: queuing is free, and
		// the claim refuses the run where money would leave. Disabling here
		// would describe a gate the request path no longer has.
			return this.processing
				|| !this.engineConfigured
				|| this.processEffective < 1
		},
		processReason() {
			if (!this.engineConfigured) {
				return this.t('No OCR engine is configured')
			}
			return ''
		},
		processEstimate() {
			const estimate = this.processInfo.estimate || {}
			const n = this.processEffective
			const spend = this.t('{units} of {cap} pages today', {
				units: Number(this.processInfo.daily_units) || 0,
				cap: Number(this.processInfo.daily_cap_pages) || 0,
			})
			if (estimate.avg_pages === null || estimate.avg_pages === undefined) {
				return this.t('No page estimate yet.') + ' · ' + spend
			}
			const pages = Math.max(1, Math.round(estimate.avg_pages * n))
			let text = this.t('About {pages} pages', { pages })
			if (estimate.per_minute) {
				const minutes = Math.max(1, Math.round(n / estimate.per_minute))
				text += ' · ' + this.t('about {minutes} min', { minutes })
			}
			return text + ' · ' + spend
		},
	},
	watch: {
		// The search goes to the server, so it waits until typing pauses:
		// one query per keystroke is a 200-row fetch per letter.
		pathQuery() {
			window.clearTimeout(this.searchTimer)
			// Loud, not quiet: a chip or a search is the user asking, and a
			// failed ask must not leave the old rows standing under a new
			// filter. Quiet is for the poll only.
			this.searchTimer = window.setTimeout(() => this.loadMine(), 400)
		},
		activeFilter() {
			this.loadMine()
		},
		// A group id belongs to the facet it was picked in: switching facets
		// must not keep filtering by an id the new facet has never heard of.
		attentionGroupBy() {
			this.attentionGroup = null
			this.loadScopedViews('attention')
		},
		attentionOpen(open) {
			if (open) {
				this.attentionGroup = null
				this.loadScopedViews('attention')
			}
		},
		processedGroupBy() {
			this.loadScopedViews('processed')
		},
		processedOpen(open) {
			if (open) {
				this.loadScopedViews('processed')
			}
		},
	},
	mounted() {
		this.refresh()
		this.loadMe()
		this.loadMine()
		this.startPolling()
		document.addEventListener('visibilitychange', this.onVisibilityChange)
	},
	beforeUnmount() {
		this.stopPolling()
		document.removeEventListener('visibilitychange', this.onVisibilityChange)
	},
	methods: {
		t(text, params) {
			// The real translation function, not a passthrough: a passthrough
			// makes the whole interface English in every locale, silently.
			return translate('ocrflow', text, params)
		},
		rowKey(row) {
			// Origins have separate id spaces: a job id and a ledger row id
			// can be the same number for different files.
			return `${row.origin}-${row.id}`
		},
		pathParts(path) {
			// The worklist row shows where the file lives and what it is
			// called, as two pieces rather than one truncated string: the
			// directory is long and generic, the file name is what the reader
			// is looking for, and neither may be cut off. The `/alice/files/`
			// prefix is noise inside the user's own settings, so it is dropped.
			const marker = '/files/'
			const raw = typeof path === 'string' ? path : ''
			const i = raw.indexOf(marker)
			const shown = i === -1 ? raw : raw.slice(i + marker.length)
			const cut = shown.lastIndexOf('/')
			if (cut === -1) {
				return { dir: '', name: shown }
			}
			return { dir: shown.slice(0, cut + 1), name: shown.slice(cut + 1) }
		},
		shortPath(path) {
			// The panel lives inside the user's own settings, so the
			// `/alice/files/` prefix is noise. Show what is left; keep the
			// full path in the title attribute for the ambiguous cases.
			const marker = '/files/'
			const i = typeof path === 'string' ? path.indexOf(marker) : -1
			return i === -1 ? path : path.slice(i + marker.length)
		},
		fileUrl(row) {
			// Nextcloud's own file route. The viewer decides how to open it;
			// we only know which file.
			return `/f/${row.file_id}`
		},
		bucketFor(row) {
			const code = row.code ?? ''
			if (code === 'error_file_broken') {
				return 'damaged'
			}
			if (code === 'error_source_file_zero_bytes') {
				return 'empty'
			}
			if (row.kind === 'redo') {
				return 'decide'
			}
			if (code.startsWith('error_')) {
				return 'failed'
			}
			return 'other'
		},
		clearFilters() {
			this.activeFilter = 'all'
			this.pathQuery = ''
		},
		isSelected(row) {
			return this.selected.includes(this.rowKey(row))
		},
		setSelected(row, checked) {
			const key = this.rowKey(row)
			if (checked === true && !this.selected.includes(key)) {
				this.selected = [...this.selected, key]
			}
			if (checked !== true) {
				this.selected = this.selected.filter((k) => k !== key)
			}
		},
		toggleAllVisible(checked) {
			const keys = this.visibleRows.map((row) => this.rowKey(row))
			if (checked === true) {
				this.selected = Array.from(new Set([...this.selected, ...keys]))
			} else {
				this.selected = this.selected.filter((key) => !keys.includes(key))
			}
		},
		age(seconds) {
			if (seconds < 60) {
				return this.t('just now')
			}
			const minutes = Math.floor(seconds / 60)
			if (minutes < 60) {
				return this.t('{count} min ago', { count: minutes })
			}
			const hours = Math.floor(minutes / 60)
			if (hours < 24) {
				return this.t('{count} h ago', { count: hours })
			}
			return this.t('{count} d ago', { count: Math.floor(hours / 24) })
		},
		async loadMine({ append = false, quiet = false } = {}) {
			if (!quiet) {
				this.mineBusy = true
				this.mineLoadError = ''
			}
			try {
				const query = pageQuery({
					limit: 50,
					offset: append ? (this.mineNextOffset ?? 0) : 0,
					bucket: this.activeFilter,
					q: this.pathQuery.trim(),
				})
				const { data } = await axios.get(`${BASE}/mine?${query}`, { headers: { 'OCS-APIRequest': 'true' } })
				const answer = data?.ocs?.data ?? {}
				const rows = answer.rows
				// A malformed answer must not render as "nothing needs
				// attention" — that would be a lie in the shape of a clean
				// bill of health.
				if (!Array.isArray(rows)) {
					throw new Error('unexpected answer')
				}
				const total = Number(answer.total)
				this.mineRows = append ? mergePages(this.mineRows, rows) : rows
				this.mineTotal = Number.isFinite(total) ? total : this.mineRows.length
				this.mineCounts = answer.counts ?? this.mineCounts
				this.mineNextOffset = nextOffset(this.mineRows.length, this.mineTotal)
				if (!append) {
					// A selection that survived a reload would point at rows the
					// user can no longer see. A quiet poll keeps it: the user
					// may be mid-selection and the rows only change under them.
					const keys = new Set(this.mineRows.map((row) => this.rowKey(row)))
					this.selected = this.selected.filter((key) => keys.has(key))
				}
				this.mineLoaded = true
				this.mineLoadError = ''
			} catch (e) {
				if (quiet) {
					// A poll is not the user pressing Refresh: a blip keeps the
					// last known rows and says nothing.
					return
				}
				// Keep the last known rows out of sight: a stale row next to
				// an error reads like it is still true.
				this.mineRows = []
				this.mineNextOffset = null
				this.selected = []
				this.mineMessage = ''
				this.mineLoadError = e?.response?.status ?? e?.message ?? 'unknown error'
			} finally {
				if (!quiet) {
					this.mineBusy = false
				}
			}
		},
		async loadMore() {
			await this.loadMine({ append: true })
		},
		async retry(row) {
			this.retrying = this.rowKey(row)
			await this.requestRetry([row.id])
			this.retrying = ''
		},
		async bulkRetry() {
			const ids = this.selectedRows.filter((row) => row.retryable).map((row) => row.id)
			if (!ids.length) {
				return
			}
			await this.requestRetry(ids)
		},
		async requestRetry(ids) {
			this.mineError = ''
			this.mineMessage = ''
			try {
				const { data } = await axios.post(
					`${BASE}/mine/retry`,
					{ ids },
					{ headers: { 'OCS-APIRequest': 'true' } },
				)
				const result = data?.ocs?.data ?? {}
				const retried = result.retried ?? 0
				const refused = result.refused ?? 0
				// The server reports refusals; say so rather than showing a
				// cheerful "done" for a retry that never ran.
				if (retried === 0) {
					this.mineMessage = this.t('Not queued: these rows are not yours to retry, or they are no longer waiting.')
				} else if (refused > 0) {
					this.mineMessage = this.t('{retried} queued again, {refused} left alone.', { retried, refused })
				} else {
					this.mineMessage = this.t('Queued for another attempt.')
				}
				await this.loadMine()
				// A retry re-enters the queue: the queue numbers move now,
				// not on the next poll tick.
				await this.refresh()
			} catch (e) {
				this.mineError = e?.response?.status ?? e?.message ?? 'unknown error'
			}
		},
		askDeleteRow(row) {
			this.mineError = ''
			this.mineMessage = ''
			this.deleteTarget = [row]
		},
		askDeleteSelected() {
			this.mineError = ''
			this.mineMessage = ''
			this.deleteTarget = [...this.selectedRows]
		},
		async confirmDelete() {
			const rows = this.deleteTarget ?? []
			this.deleteTarget = null
			// A row with no file id is a listing defect, not a file to delete.
			const ids = rows
				.map((row) => Number(row.file_id))
				.filter((id) => Number.isInteger(id) && id > 0)
			if (!ids.length) {
				this.mineError = this.t('These rows do not name a file, so nothing was deleted.')
				return
			}
			this.mineBusy = true
			this.mineError = ''
			this.mineMessage = ''
			try {
				if (ids.length === 1) {
					// One row: the single-file route, so a refusal and a
					// vanished file get their own answers (403 / 404).
					try {
						await axios.delete(`${BASE}/mine/${ids[0]}`, { headers: { 'OCS-APIRequest': 'true' } })
						this.mineMessage = this.t('Moved to your trash. You can restore it for about 30 days.')
					} catch (e) {
						if (e?.response?.status === 404) {
							this.mineMessage = this.t('That file was already gone.')
						} else {
							throw e
						}
					}
				} else {
					// A selection: ONE request, and the answer says what
					// happened to every id instead of a cheerful total.
					const { data } = await axios.delete(`${BASE}/mine`, {
						data: { ids },
						headers: { 'OCS-APIRequest': 'true' },
					})
					const result = data?.ocs?.data ?? {}
					const deleted = result.deleted ?? 0
					const refused = result.refused ?? 0
					if (refused > 0) {
						this.mineMessage = this.t('{deleted} moved to trash, {refused} left alone.', { deleted, refused })
					} else {
						this.mineMessage = this.t('{count} moved to your trash. You can restore them for about 30 days.', { count: deleted })
					}
				}
				this.selected = []
				await this.loadMine()
				// A delete takes rows out of the queue world too.
				await this.refresh()
			} catch (e) {
				this.mineError = e?.response?.status ?? e?.message ?? 'unknown error'
			} finally {
				this.mineBusy = false
			}
		},

		// The effective number: a field that says 25 when three are left is a
		// label that lies about what the click will do.

		async processAll() {
			const limit = this.processEffective
			if (limit < 1 || this.processing) {
				return
			}
			this.processing = true
			this.processMessage = ''
			try {
				const { data } = await axios.post(
					`${BASE}/process`,
					{ limit },
					{ headers: { 'OCS-APIRequest': 'true' } },
				)
				const result = data?.ocs?.data ?? {}
				this.processMessage = this.t(
					'{queued} queued, {remaining} left to process.',
					{ queued: result.queued ?? 0, remaining: result.remaining ?? 0 },
				)
				if ((result.refused ?? 0) > 0) {
					this.processMessage += ' ' + this.t('{count} could not be queued.', { count: result.refused })
				}
				if ((result.skipped_young ?? 0) > 0) {
					this.processMessage += ' ' + this.t('{count} still settling.', { count: result.skipped_young })
				}
				await this.refresh()
			} catch (e) {
				const status = e?.response?.status
				if (status === 409) {
					this.processMessage = this.t('No OCR engine is configured')
				} else if (status === 429) {
					// The button path no longer enforces the day (the claim
					// does), so a 429 here is the server saying "later" —
					// show what it said rather than a limit that moved.
					this.processMessage = this.t('Could not queue: {reason}', {
						reason: e?.response?.data?.ocs?.data?.message ?? String(status),
					})
				} else if (status === 403) {
					this.processMessage = this.t('OCR is not enabled for your account.')
				} else {
					this.processMessage = this.t('Could not queue: {reason}', {
						reason: status ?? e?.message ?? 'unknown error',
					})
				}
			} finally {
				this.processing = false
			}
		},
		/**
		 * Save the field on change, debounced. Blur would lose the value: the
		 * field is disabled while a run is in flight, and a disabled input
		 * fires no blur.
		 */
		rememberBatchSize() {
			clearTimeout(this.batchSaveTimer)
			this.batchSaveTimer = setTimeout(async () => {
				// Clamp after typing settles, not per keystroke: an empty
				// field is a pause while typing, not a request for zero.
				const wanted = Number(this.batchSize)
				if (!Number.isFinite(wanted) || wanted < 1) {
					return
				}
				const clamped = Math.min(wanted, this.processFieldMax)
				if (clamped !== wanted) {
					this.batchSize = clamped
				}
				try {
					// Save the ask, not the clamp: the clamp is what the count
					// forced today, and remembering it froze the field at 1 the
					// next time many files were back.
					await axios.post(
						`${BASE}/process/limit`,
						{ size: wanted },
						{ headers: { 'OCS-APIRequest': 'true' } },
					)
				} catch (e) {
					// A preference that did not save is not worth an error banner.
				}
			}, 600)
		},
		applyStatus(data) {
			this.counts = data?.ocs?.data?.queue ?? {}
			// The reasons behind the Skipped total, each with the sentence
			// the app already writes for its code. Server-side so the
			// reader here stays dumb, and so a new reason needs no release.
			this.blocks = data?.ocs?.data?.blocks ?? []
			this.summary = data?.ocs?.data?.summary ?? this.summary
			this.views = data?.ocs?.data?.views ?? this.views
			const process = data?.ocs?.data?.process
			if (process) {
				this.processInfo = { ...this.processInfo, ...process }
				// Only adopt the stored preference on the first read: a
				// reload while someone is typing must not undo the typing.
				if (!this.batchLoaded) {
					// 25 by default — or the smaller stored ask — but never
					// more than the files that actually need processing.
					this.batchSize = Math.min(Number(process.batch_size) || 25, this.processFieldMax)
					this.batchLoaded = true
				}
			}
			this.updatedAt = new Date().toLocaleTimeString()
		},
		// Live numbers: one quiet re-read every 5 s while the tab is looked
		// at. Quiet means no `busy` flicker and no error card on a blip —
		// stale numbers for a moment beat an error that flaps. A hidden tab
		// polls nothing at all.
		startPolling() {
			this.stopPolling()
			this.pollTimer = window.setInterval(() => {
				if (document.visibilityState === 'visible') {
					this.poll()
				}
			}, 5000)
		},
		stopPolling() {
			if (this.pollTimer) {
				window.clearInterval(this.pollTimer)
				this.pollTimer = null
			}
		},
		onVisibilityChange() {
			// Coming back to the tab: the numbers may be minutes old, so read
			// at once instead of waiting for the next tick.
			if (document.visibilityState === 'visible') {
				this.poll()
			}
		},
		async poll() {
			try {
				const { data } = await axios.get(`${BASE}/status`, { headers: { 'OCS-APIRequest': 'true' } })
				this.applyStatus(data)
			} catch (e) {
				// A poll is not the user pressing Refresh: a failed one keeps
				// the last good numbers and says nothing.
			}
			// The list moves when the numbers do: a heading that ticks down
			// over a frozen list is the third way this section used to lie.
			// Only while it is open — a collapsed section is not watching.
			if (this.attentionOpen) {
				await this.loadMine({ quiet: true })
			}
		},
		async toggleProcessed() {
			this.processedOpen = !this.processedOpen
			if (this.processedOpen) {
				await this.loadScopedViews('processed')
			}
		},
		// One scope, cached: the groupings a card shows come from the server
		// with the scope applied, so the card can never drift into showing
		// another card's files. Cached per scope — reopening a card replays
		// what it read, and the poll refreshes the numbers it owns.
		async loadScopedViews(scope) {
			if (this.scopedViews[scope]) {
				return
			}
			if (scope === 'processed') {
				this.processedLoading = true
			}
			try {
				const { data } = await axios.get(`${BASE}/status?scope=${scope}`, { headers: { 'OCS-APIRequest': 'true' } })
				this.scopedViews = { ...this.scopedViews, [scope]: data?.ocs?.data?.views ?? {} }
			} catch (e) {
				// A failed grouping read leaves the expansion saying so, not
				// showing numbers it invented.
				this.scopedViews = { ...this.scopedViews, [scope]: {} }
			} finally {
				if (scope === 'processed') {
					this.processedLoading = false
				}
			}
		},
		async refresh() {
			this.busy = true
			this.error = ''
			try {
				const { data } = await axios.get(`${BASE}/status`, { headers: { 'OCS-APIRequest': 'true' } })
				this.applyStatus(data)
			} catch (e) {
				this.error = `Could not read the queue: ${e?.response?.status ?? e?.message ?? 'unknown error'}`
			} finally {
				this.busy = false
			}
		},
		async loadMe() {
			try {
				const { data } = await axios.get(`${BASE}/me`, { headers: { 'OCS-APIRequest': 'true' } })
				const me = data?.ocs?.data ?? {}
				this.autoOcrEnabled = me.auto_ocr_enabled !== false
				this.engine = me.engine ?? ''
				this.engineConfigured = me.engine_configured !== false
			} catch (e) {
				// Not being able to read the state must not hide the queue: the
				// panel still works, it just cannot say whether OCR is on.
				this.engineConfigured = true
			}
		},
		async setAutoOcrEnabled(value) {
			// One-way binding: the switch shows what the server last confirmed.
			// Inverting on failure would show the opposite of the truth — the
			// state is the server's answer, not the click.
			this.busy = true
			this.error = ''
			try {
				await axios.put(
					`${BASE}/me`,
					{ auto_ocr_enabled: value === true },
					{ headers: { 'OCS-APIRequest': 'true' } },
				)
				this.autoOcrEnabled = value === true
			} catch (e) {
				this.error = `Could not save your choice: ${e?.response?.status ?? e?.message ?? 'unknown error'}`
			} finally {
				this.busy = false
			}
		},
		async scan() {
			const path = this.folder.trim()
			if (path === '') {
				return
			}
			this.busy = true
			this.error = ''
			this.lastScan = ''
			try {
				const { data } = await axios.post(
					`${BASE}/scan`,
					{ path },
					{ headers: { 'OCS-APIRequest': 'true' } },
				)
				this.lastScan = data?.ocs?.data?.queued
					? `Scan queued for /${path} — progress appears in the counts above.`
					: 'The scan request was accepted.'
				await this.refresh()
			} catch (e) {
				this.error = `Could not queue the scan: ${e?.response?.status ?? e?.message ?? 'unknown error'}`
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.ocrflow-panel{
	max-width: 40rem;
}

/* Nextcloud's app-navigation toggle is `position: fixed` at top:50px, 44x44
   at the inline start (core/css/server.css), so without top padding the first
   line of the panel sits underneath it. Reserve its height when narrow. */
@media (max-width: 1024px) {
.ocrflow-panel{
		padding-top: calc(var(--default-grid-baseline, 4px) * 12);
	}
}

.ocrflow-panel__intro,
.ocrflow-panel__empty,
.ocrflow-panel__updated{
	color: var(--color-text-maxcontrast);
}

.ocrflow-panel__heading{
	margin-top: calc(var(--default-grid-baseline, 4px) * 6);
}

/* The heading is a button now: the section is collapsed by default, and this is
   the only thing to click. It must look like a heading, not like a control. */
.ocrflow-panel__heading--toggle{
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline, 4px) * 2);
	width: 100%;
	padding: calc(var(--default-grid-baseline, 4px) * 2) 0;
	background: none;
	border: 0;
	border-bottom: 1px solid var(--color-border);
	color: inherit;
	font: inherit;
	font-weight: bold;
	text-align: start;
	cursor: pointer;
}

.ocrflow-panel__heading--toggle:hover,
.ocrflow-panel__heading--toggle:focus-visible{
	color: var(--color-primary-element);
}

.ocrflow-panel__heading--toggle:focus-visible{
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

.ocrflow-panel__heading-count{
	font-weight: normal;
	color: var(--color-text-maxcontrast);
}

.ocrflow-panel__chevron{
	margin-inline-start: auto;
	width: 8px;
	height: 8px;
	border-right: 2px solid currentColor;
	border-bottom: 2px solid currentColor;
	transform: rotate(45deg);
	transition: transform 120ms ease-in-out;
}

.ocrflow-panel__chevron.is-open{
	transform: rotate(-135deg);
}

.ocrflow-panel__attention{
	margin-top: calc(var(--default-grid-baseline, 4px) * 2);
}

/* The rows scroll, the controls above them do not: tabs and "select all shown"
   are how the list is read, so they stay where the eye already is. */
.ocrflow-panel__mine-feedback{
	margin: calc(var(--default-grid-baseline, 4px) * 2) 0;
}

.ocrflow-panel__mine-scroll{
	max-height: 22rem;
	overflow-y: auto;
	overscroll-behavior: contain;
	padding-inline-end: calc(var(--default-grid-baseline, 4px) * 1);
}

.ocrflow-panel__form{
	display: flex;
	gap: calc(var(--default-grid-baseline, 4px) * 2);
	align-items: flex-end;
	flex-wrap: wrap;
	margin-top: calc(var(--default-grid-baseline, 4px) * 2);
}

/* On a phone the input and the button cannot share a row: the button shrinks
   until its label truncates to "S…". Stack them instead — one full-width field,
   one full-width action. */
@media (max-width: 600px) {
.ocrflow-panel__form{
		flex-direction: column;
		align-items: stretch;
	}
}

.ocrflow-panel__actions{
	display: flex;
	gap: 0.75rem;
	align-items: center;
	margin-top: 1.5rem;
}

.ocrflow-panel__error{
	margin-bottom: 1rem;
}

/* Filters: chips wrap, the search takes the rest of the line. Both are
   controls for the list below, so they sit above it and above the header. */
.ocrflow-panel__filters{
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline, 4px) * 3);
	align-items: flex-end;
	margin-top: calc(var(--default-grid-baseline, 4px) * 3);
}

.ocrflow-panel__chips{
	display: flex;
	flex-wrap: wrap;
	gap: var(--default-grid-baseline, 4px);
}

/* A chip must not shrink its label to "...": it wraps onto its own line
   instead, which is what the flex-wrap above is for. */
.ocrflow-panel__chips :deep(.button-vue){
	flex: 0 0 auto;
	white-space: nowrap;
}

.ocrflow-panel__search{
	flex: 1 1 12rem;
	min-width: 0;
}

.ocrflow-panel__list-head{
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: calc(var(--default-grid-baseline, 4px) * 2);
	flex-wrap: wrap;
	margin-top: calc(var(--default-grid-baseline, 4px) * 3);
}

.ocrflow-panel__list-count{
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
	font-variant-numeric: tabular-nums;
}

.ocrflow-panel__mine-row.is-selected{
	background-color: var(--color-background-hover);
}

.ocrflow-panel__mine-row :deep(.button-vue){
	flex: 0 0 auto;
	white-space: nowrap;
}

/* The selection bar follows the scroll: the rows it acts on may be above or
   below the fold, and a bar that scrolls away is a bar nobody finds. */
.ocrflow-panel__bulk{
	position: sticky;
	bottom: 0;
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline, 4px) * 2);
	margin-top: calc(var(--default-grid-baseline, 4px) * 2);
	padding: calc(var(--default-grid-baseline, 4px) * 2);
	background-color: var(--color-main-background);
	border-top: 2px solid var(--color-border);
	z-index: 1;
}

.ocrflow-panel__bulk-count{
	font-weight: bold;
	font-variant-numeric: tabular-nums;
}

/* --- the three numbers and the detailed grouping -------------------------- */
.ocrflow-panel__summary{
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr));
	gap: calc(var(--default-grid-baseline, 4px) * 3);
	margin-top: calc(var(--default-grid-baseline, 4px) * 4);
}

.ocrflow-panel__summary-card{
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline, 4px);
	padding: calc(var(--default-grid-baseline, 4px) * 4);
	border-radius: var(--border-radius-large, 8px);
	background: var(--color-background-hover);
}

.ocrflow-panel__summary-card--error{
	background: var(--color-error-hover, var(--color-background-hover));
}

.ocrflow-panel__summary-count{
	font-size: 1.6rem;
	font-weight: 700;
	line-height: 1;
}

.ocrflow-panel__summary-label{
	color: var(--color-text-maxcontrast);
}

.ocrflow-panel__summary-card--toggle{
	text-align: left;
	border: 0;
	font: inherit;
	color: inherit;
	cursor: pointer;
}

.ocrflow-panel__summary-card--toggle:hover{
	background: var(--color-background-dark, var(--color-background-hover));
}

.ocrflow-panel__summary-card--toggle .ocrflow-panel__chevron{
	margin-top: auto;
	align-self: flex-end;
}

.ocrflow-panel__processed{
	margin-top: calc(var(--default-grid-baseline, 4px) * 3);
}

.ocrflow-panel__groupby{
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline, 4px) * 2);
	margin: calc(var(--default-grid-baseline, 4px) * 2) 0;
}

.ocrflow-panel__group{
	display: flex;
	align-items: center;
	gap: var(--default-grid-baseline, 4px);
	color: var(--color-text-maxcontrast);
}

/* --- the report: six blocks of files ------------------------------------- */

.ocrflow-panel__note{
	margin: calc(var(--default-grid-baseline, 4px) * 2) 0 0;
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
}

.ocrflow-panel__block{
	margin-top: calc(var(--default-grid-baseline, 4px) * 4);
}

/* The heading is a row, not a paragraph: label left, total right, on the same
   baseline as the rows underneath it. */
.ocrflow-panel__block-heading{
	display: flex;
	align-items: baseline;
	justify-content: space-between;
	gap: calc(var(--default-grid-baseline, 4px) * 3);
	margin: 0;
	font-size: 0.95em;
	font-weight: 600;
}

.ocrflow-panel__count{
	flex: 0 0 auto;
	font-variant-numeric: tabular-nums;
	white-space: nowrap;
}

.ocrflow-panel__counts li.is-below-bar .ocrflow-panel__status,
.ocrflow-panel__counts li.is-below-bar .ocrflow-panel__count{
	color: var(--color-warning-text, var(--color-text-maxcontrast));
}

/* The one block whose numbers are a problem, not just a count. */
.ocrflow-panel__process{
	display: flex;
	align-items: flex-end;
	gap: calc(var(--default-grid-baseline, 4px) * 2);
	margin-top: calc(var(--default-grid-baseline, 4px) * 2);
}

.ocrflow-panel__batch{
	width: 9rem;
}

/* Hint lines sit under a control that spends money: quiet, not shouting. */
.ocrflow-panel__hint{
	margin: calc(var(--default-grid-baseline, 4px) * 1) 0 0;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.ocrflow-panel__block--error .ocrflow-panel__count{
	color: var(--color-error-text, var(--color-error));
}

</style>
