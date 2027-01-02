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

				<NcDialog
			v-if="deleteTarget"
			:name="t('Move to trash?')"
			:message="deleteMessage"
			:buttons="deleteButtons"
			@closing="deleteTarget = null" />

		<section class="ocrflow-panel__summary" aria-label="Library summary">
			<!-- The two doors: the cards are the panel's spine, and each
			     door opens its own expansion beneath the row. -->
			<button
				type="button"
								:class="summary.attention > 0
					? 'ocrflow-panel__summary-card--warning'
					: 'ocrflow-panel__summary-card--clear'"
				class="ocrflow-panel__summary-card ocrflow-panel__summary-card--toggle"
				aria-controls="ocrflow-panel-attention"
				:aria-expanded="attentionOpen ? 'true' : 'false'"
				@click="attentionOpen = !attentionOpen">
				<span class="ocrflow-panel__summary-count">{{ summary.attention }}</span>
				<span class="ocrflow-panel__summary-label">{{ t('Needs attention') }}</span>
				<span class="ocrflow-panel__chevron" :class="{ 'is-open': attentionOpen }" aria-hidden="true" />
			</button>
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

		<!-- A failed load is not something to hide behind a collapsed section. -->
		<NcNoteCard v-if="mineLoadError" type="error">
			{{ t('Could not read your files: {reason}', { reason: mineLoadError }) }}
		</NcNoteCard>
		<div v-if="attentionOpen" id="ocrflow-panel-attention" class="ocrflow-panel__attention">
			<!-- The notice sits outside the v-if chain so it is shown even
			     when the fallback (All) list is itself empty. -->
			<p v-if="drainedNotice" class="ocrflow-panel__drained" role="status">
				{{ t('Nothing left in this group.') }}
			</p>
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
					<!-- The tabs are rendered from the server's own facet counts,
					     never from the rows on this page: a tab that only counted
					     the page would contradict the heading above it. -->
					<div class="ocrflow-panel__chips" role="tablist" :aria-label="t('Filter by outcome')">
						<NcButton
							v-for="tab in tabs"
							:key="tab.id"
							:pressed="activeFilter === tab.id"
							variant="tertiary"
							class="ocrflow-panel__tab"
							@click="selectTab(tab.id)">
							{{ tab.label }} ({{ tab.count }})
						</NcButton>
					</div>
					<NcTextField
						v-model="pathQuery"
						class="ocrflow-panel__search"
						:label="t('Search by path')"
						placeholder="Scans/2026" />
				</div>

				<!-- The producer chips only exist inside the foreign tab: they
				     narrow that bucket, they are not another top-level tab. -->
				<div
					v-if="isForeignTab && foreignChips.length"
					class="ocrflow-panel__chips ocrflow-panel__foreign"
					role="group"
					:aria-label="t('Filter by producer')">
					<NcButton
						v-for="chip in foreignChips"
						:key="chip.key"
						:pressed="activeForeign === chip.value"
						variant="tertiary"
						class="ocrflow-panel__facet"
						@click="toggleForeign(chip.value)">
						{{ chip.label }} · {{ chip.count }}
					</NcButton>
				</div>

				<div class="ocrflow-panel__list-head">
					<NcCheckboxRadioSwitch
						type="checkbox"
						:checked="allVisibleSelected"
						@update:checked="toggleAllVisible">
						{{ t('Select all shown ({count})', { count: visibleRows.length }) }}
					</NcCheckboxRadioSwitch>
					<NcButton
						class="ocrflow-panel__select-all"
						variant="tertiary"
						:disabled="mineBusy || countsStale || !mineFiltered || mineTotal < 1"
						@click="selectAllMatching">
						{{ t('Select all {count} matching', { count: mineTotal }) }}
					</NcButton>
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
				<div v-if="selectedCount || filterSelection" class="ocrflow-panel__bulk">
					<span class="ocrflow-panel__bulk-count">
						{{ t('{count} selected', { count: filterSelection ? filterSelectionCount : selectedCount }) }}
					</span>
					<!-- A filter selection is the server's count over the whole
					     bucket; the retry sends the filter, not a page of ids. -->
					<template v-if="filterSelection">
						<NcButton
							:disabled="mineBusy || countsStale"
							@click="bulkRetryFilter">
							{{ t('Retry {count}', { count: filterSelectionCount }) }}
						</NcButton>
						<NcButton variant="tertiary" @click="clearFilterSelection">
							{{ t('Clear') }}
						</NcButton>
					</template>
					<template v-else>
						<NcButton
							v-if="selectedRetryableCount"
							:disabled="mineBusy || countsStale"
							@click="bulkRetry">
							{{ t('Retry {count}', { count: selectedRetryableCount }) }}
						</NcButton>
						<NcButton variant="error" :disabled="mineBusy || countsStale" @click="askDeleteSelected">
							{{ t('Delete {count}', { count: selectedCount }) }}
						</NcButton>
					</template>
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


		<div v-if="processedOpen" id="ocrflow-panel-processed" class="ocrflow-panel__processed">
			<p v-if="processedLoading" class="ocrflow-panel__empty">
				{{ t('Reading your files…') }}
			</p>
			<p v-else-if="!processedGroupRows.length" class="ocrflow-panel__empty">
				{{ t('Nothing has been processed yet.') }}
			</p>
			<template v-else>
								<!-- The facets as tabs, the worklist's chips in a quieter
				     key: one control learned once, on both cards. -->
				<div class="ocrflow-panel__chips" role="group" :aria-label="t('Group by')">
					<NcButton
						v-for="option in groupOptions"
						:key="option.id"
						:pressed="processedGroupBy === option.id"
						variant="tertiary"
						@click="processedGroupBy = option.id">
						{{ option.label }}
					</NcButton>
				</div>
				<!-- Counts, not rows: this panel is the truth about the files,
				     and browsing the files themselves is the Files app's job. -->
				<GroupBars :rows="processedGroupRows" hide-empty />
			</template>
		</div>

		<!-- The cards are the whole truth; the blocks they replaced are gone.
		     What a person can still act on lives with its card: processing
		     under "Not processed yet", everything else under its expansion. -->
		<template v-if="Number(summary.not_processed) > 0 || queueTotal > 0">
			<form class="ocrflow-panel__process" @submit.prevent="processAll">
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
			<p v-if="processEstimate" class="ocrflow-panel__hint">
				{{ processEstimate }}
			</p>
		</template>
		<p v-else class="ocrflow-panel__hint">
			{{ t('Nothing left to process.') }}
		</p>
		<p v-if="processMessage" class="ocrflow-panel__hint">
			{{ processMessage }}
		</p>
		<p class="ocrflow-panel__hint">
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
import { mergePages, nextOffset, pageQuery, rowKey } from './lib/worklist.js'
import axios from '@nextcloud/axios'
import { t as translate } from '@nextcloud/l10n'
import FileRows from './components/FileRows.vue'
import GroupBars from './components/GroupBars.vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'

const BASE = '/ocs/v2.php/apps/ocrflow/api/v1'

// The top-level tabs are a READING of the server's `facets.reason` payload:
// the server counts the world, the panel only names the buckets. A code the
// fallback map does not know is humanized rather than hidden, and a code with
// zero files is not a tab.
const FALLBACK_LABELS = {
	error_file_broken: 'Damaged',
	damaged: 'Damaged',
	error_source_file_zero_bytes: 'Empty',
	empty: 'Empty',
	error: 'Failed',
	failed: 'Failed',
	redo: 'Suspected foreign OCR',
	decide: 'Suspected foreign OCR',
	foreign: 'Suspected foreign OCR',
}

const FALLBACK_ORDER = [
	'error_file_broken',
	'damaged',
	'error_source_file_zero_bytes',
	'empty',
	'error',
	'failed',
	'redo',
	'decide',
	'foreign',
]

// The bucket that carries the foreign-producer facet.
const FOREIGN_REASON = 'redo'

// Counts older than the 5 s poll window cannot be trusted for an action that
// says "Retry 71": the world may have moved since the number was read.
const STALE_MS = 5000

function reasonLabel(code) {
	const key = String(code ?? '')
	if (Object.prototype.hasOwnProperty.call(FALLBACK_LABELS, key)) {
		return FALLBACK_LABELS[key]
	}
	const words = key.replace(/^error_/, '').replace(/_/g, ' ').trim()
	if (words === '') {
		return key
	}
	return words.charAt(0).toUpperCase() + words.slice(1)
}

function normalizeFacets(raw) {
	const reason = {}
	const reasonSource = raw && raw.reason && typeof raw.reason === 'object' ? raw.reason : {}
	for (const [code, count] of Object.entries(reasonSource)) {
		reason[code] = Number(count) || 0
	}
	const foreign = {}
	const foreignSource = raw && raw.foreign && typeof raw.foreign === 'object' ? raw.foreign : {}
	for (const [key, entry] of Object.entries(foreignSource)) {
		if (!entry || typeof entry !== 'object') {
			continue
		}
		const label = typeof entry.label === 'string' && entry.label !== '' ? entry.label : 'unknown'
		foreign[key] = { label, count: Number(entry.count) || 0 }
	}
	return { reason, foreign }
}

export default {
	name: 'OcrFlowPanel',
	components: { FileRows, GroupBars, NcButton, NcCheckboxRadioSwitch, NcDialog, NcNoteCard, NcTextField },
	data() {
		return {
			pollTimer: null,
			// One status poll at a time: a slow answer must not let the next
			// interval tick (or a visibility catch-up) stack another request.
			pollInFlight: false,
			// The mine list has generations: every fresh load (tab, search,
			// poll) starts a new one, aborts whatever was still reading the
			// old one, and applies its answer only while it is still current.
			mineSeq: 0,
			mineAbort: null,
			mineAppendAbort: null,
			minePending: 0,
			disposed: false,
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
			// The server's facets: reason counts over the world, and the
			// foreign producers inside the redo bucket. Updated with every
			// list answer; `mineFacetsAt` is when the numbers were read.
			mineFacets: { reason: {}, foreign: {} },
			mineFacetsAt: 0,
			nowTick: typeof Date !== 'undefined' ? Date.now() : 0,
			// The foreign producer chip chosen inside the foreign tab, by
			// the raw string the server filters on (or "unknown").
			activeForeign: null,
			// A filter-based selection: the active filter object the retry
			// sends instead of a page of row ids. Null when rows are selected.
			filterSelection: null,
			// True after the active tab drained and the panel fell back to All.
			drainedNotice: false,
			suppressFilterLoad: false,
			keepDrainedNotice: false,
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
		groupOptions() {
			return [
				{ id: 'outcome', label: this.t('Outcome') },
				{ id: 'how', label: this.t('How it was handled') },
				{ id: 'source', label: this.t('Source') },
				{ id: 'folder', label: this.t('Folder') },
				{ id: 'engine', label: this.t('Reader') },
			]
		},
		processedGroupRows() {
			const rows = this.scopedViews.processed?.[this.processedGroupBy] ?? []
			return rows.filter((row) => (Number(row.count) || 0) > 0)
		},
		queueTotal() {
			return (Number(this.counts?.queued) || 0) + (Number(this.counts?.claimed) || 0)
		},
		// The tabs the server's reason facet supports right now: All first
		// and always visible, every bucket with a non-zero count, zero-count
		// buckets hidden. No hardcoded tab list to drift out of date.
		tabs() {
			const listed = [
				{
					id: 'all',
					label: this.t('All'),
					count: Number(this.mineCounts?.all) || Number(this.mineTotal) || 0,
				},
			]
			const reason = this.mineFacets?.reason ?? {}
			const codes = Object.keys(reason)
				.filter((code) => (Number(reason[code]) || 0) > 0)
				.sort((a, b) => {
					const ia = FALLBACK_ORDER.indexOf(a)
					const ib = FALLBACK_ORDER.indexOf(b)
					if (ia !== -1 && ib !== -1) {
						return ia - ib
					}
					if (ia !== -1) {
						return -1
					}
					if (ib !== -1) {
						return 1
					}
					return a.localeCompare(b)
				})
				.map((code) => ({
					id: code,
					label: this.t(reasonLabel(code)),
					count: Number(reason[code]) || 0,
				}))
			return [...listed, ...codes]
		},
		isForeignTab() {
			return this.activeFilter === FOREIGN_REASON
		},
		// Producer chips inside the foreign tab, from facets.foreign. The
		// label is the raw producer string; "unknown" is spelled out.
		foreignChips() {
			const foreign = this.mineFacets?.foreign ?? {}
			return Object.entries(foreign)
				.filter(([, entry]) => entry && (Number(entry.count) || 0) > 0)
				.map(([key, entry]) => {
					const raw = entry.label === 'unknown' || entry.label === '' ? 'unknown' : entry.label
					return {
						key,
						value: raw,
						label: raw === 'unknown' ? this.t('Unknown producer') : raw,
						count: Number(entry.count) || 0,
					}
				})
				.sort((a, b) => (b.count - a.count) || a.label.localeCompare(b.label))
		},
		// Stale when the last list answer is older than the poll window.
		countsStale() {
			return (Number(this.nowTick) || 0) - (Number(this.mineFacetsAt) || 0) > STALE_MS
		},
		// The server resolved this number for the active filter; the bulk bar
		// shows it rather than counting the visible page.
		filterSelectionCount() {
			return Number(this.mineTotal) || 0
		},
		mineFiltered() {
			return this.activeFilter !== 'all' || this.pathQuery.trim() !== ''
		},
		visibleRows() {
			// Already narrowed by the server: the chips and the search are the
			// query, what is loaded is what matches.
			return this.mineRows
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
			// A drained-tab fallback switches to All itself and reloads once,
			// so the watcher must not fire a second request for the same move.
			if (this.suppressFilterLoad) {
				this.suppressFilterLoad = false
				return
			}
			this.filterSelection = null
			this.loadMine()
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
		this.disposed = true
		this.stopPolling()
		document.removeEventListener('visibilitychange', this.onVisibilityChange)
		if (this.searchTimer) {
			window.clearTimeout(this.searchTimer)
			this.searchTimer = null
		}
		if (this.mineAbort) {
			this.mineAbort.abort()
			this.mineAbort = null
		}
		if (this.mineAppendAbort) {
			this.mineAppendAbort.abort()
			this.mineAppendAbort = null
		}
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
			this.activeForeign = null
			this.filterSelection = null
			this.drainedNotice = false
			this.pathQuery = ''
		},
		selectTab(id) {
			if (this.activeFilter === id) {
				return
			}
			this.activeForeign = null
			this.filterSelection = null
			this.drainedNotice = false
			this.activeFilter = id
		},
		toggleForeign(value) {
			this.activeForeign = this.activeForeign === value ? null : value
			this.filterSelection = null
			this.drainedNotice = false
			this.loadMine()
		},
		// The active filter object: reason + foreign producer + the path
		// search when one is typed. This is what select-all sends.
		buildFilter() {
			const filter = {
				reason: this.activeFilter === 'all' ? null : this.activeFilter,
				foreign_source: this.activeForeign ?? null,
			}
			if (this.pathQuery.trim() !== '') {
				filter.q = this.pathQuery.trim()
			}
			return filter
		},
		// "Select all N": an explicit selection of the server-resolved filter,
		// not of the page's visible ids. The bulk bar shows the server count.
		selectAllMatching() {
			if (!this.mineFiltered) {
				return
			}
			this.selected = []
			this.filterSelection = this.buildFilter()
		},
		clearFilterSelection() {
			this.filterSelection = null
		},
		isSelected(row) {
			return this.selected.includes(this.rowKey(row))
		},
		setSelected(row, checked) {
			const key = this.rowKey(row)
			if (checked === true && !this.selected.includes(key)) {
				this.selected = [...this.selected, key]
				this.filterSelection = null
			}
			if (checked !== true) {
				this.selected = this.selected.filter((k) => k !== key)
			}
		},
		toggleAllVisible(checked) {
			const keys = this.visibleRows.map((row) => this.rowKey(row))
			this.filterSelection = null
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
			if (this.disposed) {
				return
			}
			if (!quiet) {
				this.minePending += 1
				this.mineBusy = true
				this.mineLoadError = ''
			}
			// A fresh load is a new generation: abort the old fresh read and
			// any load-more that was still appending to the old list. An append
			// stays in the current generation and only replaces an earlier
			// append, so it can never cancel the base page it extends.
			let token
			let controller = null
			if (append) {
				if (this.mineAppendAbort) {
					this.mineAppendAbort.abort()
				}
				token = this.mineSeq
				if (typeof AbortController !== 'undefined') {
					controller = new AbortController()
					this.mineAppendAbort = controller
				}
			} else {
				this.mineSeq += 1
				token = this.mineSeq
				if (this.mineAbort) {
					this.mineAbort.abort()
				}
				if (this.mineAppendAbort) {
					this.mineAppendAbort.abort()
					this.mineAppendAbort = null
				}
				if (typeof AbortController !== 'undefined') {
					controller = new AbortController()
					this.mineAbort = controller
				}
			}
			const signal = controller?.signal
			try {
				const query = pageQuery({
					limit: 50,
					offset: append ? (this.mineNextOffset ?? 0) : 0,
					q: this.pathQuery.trim(),
				})
				// The active filter rides to the server: reason is the
				// canonical tab code, foreign_source the raw producer string.
				const params = [query]
				if (this.activeFilter !== 'all') {
					params.push(`reason=${encodeURIComponent(this.activeFilter)}`)
				}
				if (this.activeForeign) {
					params.push(`foreign_source=${encodeURIComponent(this.activeForeign)}`)
				}
				const { data } = await axios.get(`${BASE}/mine?${params.join('&')}`, { headers: { 'OCS-APIRequest': 'true' }, signal })
				// The answer belongs to the generation that asked for it; an
				// aborted or superseded reply must not touch the current list.
				if (this.disposed || token !== this.mineSeq) {
					return
				}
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
				this.mineFacets = normalizeFacets(answer.facets)
				this.mineFacetsAt = Date.now()
				this.nowTick = this.mineFacetsAt
				this.mineNextOffset = nextOffset(this.mineRows.length, this.mineTotal)
				if (!append) {
					// A selection that survived a reload would point at rows the
					// user can no longer see. A quiet poll keeps it: the user
					// may be mid-selection and the rows only change under them.
					const keys = new Set(this.mineRows.map((row) => this.rowKey(row)))
					this.selected = this.selected.filter((key) => keys.has(key))
					// A tab (or producer chip) that drained to zero after an
					// action is not a place to stand: fall back to All and say
					// so, rather than showing an empty tab as if it were true.
					const hadFallback = this.keepDrainedNotice === true
					this.keepDrainedNotice = false
					if (!hadFallback) {
						this.drainedNotice = false
					}
					const drained = this.drainedTarget()
					if (drained) {
						this.filterSelection = null
						this.activeForeign = drained === 'foreign' ? null : this.activeForeign
						if (drained === 'reason') {
							this.suppressFilterLoad = true
							this.activeFilter = 'all'
							this.activeForeign = null
						}
						this.drainedNotice = true
						this.keepDrainedNotice = true
						await this.loadMine()
						this.suppressFilterLoad = false
						return
					}
				}
				this.mineLoaded = true
				this.mineLoadError = ''
			} catch (e) {
				// Aborted, superseded, or already gone: no state may change.
				const cancelled = signal?.aborted
					|| e?.code === 'ERR_CANCELED'
					|| e?.name === 'AbortError'
					|| e?.name === 'CanceledError'
				if (this.disposed || token !== this.mineSeq || cancelled) {
					return
				}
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
					this.minePending = Math.max(0, this.minePending - 1)
					if (this.minePending === 0) {
						this.mineBusy = false
					}
				}
				if (append) {
					if (this.mineAppendAbort === controller) {
						this.mineAppendAbort = null
					}
				} else if (this.mineAbort === controller) {
					this.mineAbort = null
				}
			}
		},
		// Which tab/chip has no files left, if any: 'reason' for a whole tab,
		// 'foreign' for a producer chip inside the foreign tab.
		drainedTarget() {
			const reason = this.mineFacets?.reason ?? {}
			if (this.activeFilter !== 'all' && (Number(reason[this.activeFilter]) || 0) === 0) {
				return 'reason'
			}
			if (this.activeForeign) {
				const foreign = this.mineFacets?.foreign ?? {}
				const entry = Object.entries(foreign).find(([key, value]) => {
					const raw = value?.label === 'unknown' || !value?.label ? 'unknown' : value.label
					return key === this.activeForeign || raw === this.activeForeign
				})
				if (!entry || (Number(entry[1]?.count) || 0) === 0) {
					return 'foreign'
				}
			}
			return null
		},
		async loadMore() {
			await this.loadMine({ append: true })
		},
		async retry(row) {
			this.retrying = this.rowKey(row)
			// The origin tag routes the id to its own table: job ids and
			// Decide row ids share the numeric space, and a bare id let an
			// unrelated job answer the retry for a Decide row.
			await this.requestRetry([{ id: row.id, origin: row.origin }])
			this.retrying = ''
		},
		async bulkRetry() {
			const ids = this.selectedRows.filter((row) => row.retryable).map((row) => ({ id: row.id, origin: row.origin }))
			if (!ids.length) {
				return
			}
			await this.requestRetry(ids)
		},
		// Bucket-level retry: the request carries the filter, the server
		// resolves the ids and refuses the ones that are not retryable.
		async bulkRetryFilter() {
			if (!this.filterSelection) {
				return
			}
			await this.requestRetry(this.filterSelection)
		},
		async requestRetry(idsOrFilter) {
			this.mineError = ''
			this.mineMessage = ''
			// Existing per-row/selection behavior sends {ids}; a filter-based
			// selection sends {filter}. The server answers both shapes.
			const payload = Array.isArray(idsOrFilter) ? { ids: idsOrFilter } : { filter: idsOrFilter }
			try {
				const { data } = await axios.post(
					`${BASE}/mine/retry`,
					payload,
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
				this.filterSelection = null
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
			if (this.disposed) {
				return
			}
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
				// The clock moves even when a poll is skipped or fails: counts
				// age out of the window and the bulk bar stops trusting them.
				this.nowTick = Date.now()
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
			// at once instead of waiting for the next tick. A hidden tab polls
			// nothing, and overlapping catch-ups coalesce on the poll guard.
			if (document.visibilityState === 'visible' && !this.disposed) {
				this.poll()
			}
		},
		async poll() {
			if (this.disposed || this.pollInFlight) {
				return
			}
			if (document.visibilityState !== 'visible') {
				return
			}
			this.pollInFlight = true
			try {
				try {
					const { data } = await axios.get(`${BASE}/status`, { headers: { 'OCS-APIRequest': 'true' } })
					if (this.disposed) {
						return
					}
					this.applyStatus(data)
				} catch (e) {
					// A poll is not the user pressing Refresh: a failed one
					// keeps the last good numbers and says nothing.
				}
				// The list moves when the numbers do: a heading that ticks down
				// over a frozen list is the third way this section used to lie.
				// Only while it is open — a collapsed section is not watching.
				if (this.attentionOpen && !this.disposed && document.visibilityState === 'visible') {
					await this.loadMine({ quiet: true })
				}
			} finally {
				this.pollInFlight = false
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
				if (this.disposed) {
					return
				}
				const me = data?.ocs?.data ?? {}
				this.autoOcrEnabled = me.auto_ocr_enabled !== false
				this.engine = me.engine ?? ''
				this.engineConfigured = me.engine_configured !== false
			} catch (e) {
				if (this.disposed) {
					return
				}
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
	margin-top: calc(var(--default-grid-baseline, 4px) * 3);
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

/* Attention is a warning about files, not a failure of the app. The
/* The card carries its meaning in the fill, so the ink must be NC's
   paired `-text` token, which flips automatically per theme (the old
   hardcoded black/white inks failed two combos outright: bright
   green + white was 1.18:1, dark amber + black 1.63:1). The fallbacks
   are a tinted set whose own pairings are pinned by
   tests/js/panelSummaryCardContrast.test.js. The toggle rule's
   `color: inherit` outranks a single class, so the ink is restated at
   the toggle's own specificity. */
.ocrflow-panel__summary-card--warning,
.ocrflow-panel__summary-card--warning.ocrflow-panel__summary-card--toggle{
	background: var(--color-warning, #ffd28f);
	color: var(--color-warning-text, #3d2b00);
}

.ocrflow-panel__summary-card--clear,
.ocrflow-panel__summary-card--clear.ocrflow-panel__summary-card--toggle{
	background: var(--color-success, #d8f3da);
	color: var(--color-success-text, #005416);
}

.ocrflow-panel__summary-card--warning .ocrflow-panel__summary-label,
.ocrflow-panel__summary-card--clear .ocrflow-panel__summary-label{
	color: inherit;
	opacity: 0.75;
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

/* The toned cards keep their tone on hover — a tint one step darker,
   never the generic hover wash that would erase the state. */
.ocrflow-panel__summary-card--warning.ocrflow-panel__summary-card--toggle:hover,
.ocrflow-panel__summary-card--warning.ocrflow-panel__summary-card--toggle:focus-visible{
	background: var(--color-warning-hover, #eec36b);
}

.ocrflow-panel__summary-card--clear.ocrflow-panel__summary-card--toggle:hover,
.ocrflow-panel__summary-card--clear.ocrflow-panel__summary-card--toggle:focus-visible{
	background: var(--color-success-hover, #c2e6cb);
}

.ocrflow-panel__summary-card--toggle .ocrflow-panel__chevron{
	margin-top: auto;
	align-self: flex-end;
}

.ocrflow-panel__processed{
	margin-top: calc(var(--default-grid-baseline, 4px) * 3);
	margin-bottom: calc(var(--default-grid-baseline, 4px) * 3);
}

/* --- the report: six blocks of files ------------------------------------- */

.ocrflow-panel__note{
	margin: calc(var(--default-grid-baseline, 4px) * 2) 0 0;
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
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
	margin-top: calc(var(--default-grid-baseline, 4px) * 4);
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

</style>
