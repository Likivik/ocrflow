// Dynamic tabs + foreign-producer facet + filter-based select-all.
//
// The list endpoint's new contract, pinned across the panel and the server:
//   GET  mine -> { rows, total, counts, facets: {
//          reason:  { [canonical_code]: count },
//          foreign: { [normalized_key]: { label, count } } } }
//   GET  mine -> optional query params reason, foreign_source, q
//   POST mine/retry -> { ids: [{id, origin}] } OR { filter: { reason, foreign_source, q? } }
//
// These specs drive the real Panel.vue (compiled by tests/js/utils/loadPanel.js).

import { afterEach, describe, expect, it } from 'vitest'
import { buttons, loadPanel, makeVm, renderPanel } from './utils/loadPanel.js'

const panel = await loadPanel()

const NOW = 1_000_000

const facets = {
	reason: {
		error_file_broken: 3,
		error_source_file_zero_bytes: 0,
		error: 4,
		redo: 7,
	},
	foreign: {
		geniusscan: { label: 'GeniusScan', count: 71 },
		unknown: { label: 'unknown', count: 2 },
	},
}

const row = (id, overrides = {}) => ({
	id,
	origin: 'ledger',
	path: `/alice/files/Scans/${id}.pdf`,
	retryable: true,
	code: 'redo',
	...overrides,
})

const statusAnswer = () => ({
	data: {
		ocs: {
			data: {
				queue: {},
				blocks: [],
				summary: { attention: 0, not_processed: 0, processed: 0 },
				views: {},
				process: {},
			},
		},
	},
})

/**
 * Install a fake axios on globalThis. `list` is either one answer or a list of
 * answers returned in order (the last one repeats).
 */
function installApi({ list = { rows: [], total: 0, facets }, retried = 1 } = {}) {
	const answers = Array.isArray(list) ? [...list] : [list]
	const calls = []
	const next = () => (answers.length > 1 ? answers.shift() : answers[0])
	globalThis.__panelAxios = {
		get: async (url) => {
			calls.push({ method: 'get', url })
			if (url.includes('/mine')) {
				return { data: { ocs: { data: next() } } }
			}
			return statusAnswer()
		},
		post: async (url, body) => {
			calls.push({ method: 'post', url, body })
			return { data: { ocs: { data: { retried, refused: 0 } } } }
		},
		delete: async (url, config) => {
			calls.push({ method: 'delete', url, body: config?.data })
			return { data: { ocs: { data: { deleted: 1, refused: 0 } } } }
		},
		put: async () => ({ data: {} }),
	}
	return calls
}

const baseState = (overrides = {}) => ({
	attentionOpen: true,
	mineLoaded: true,
	// One row by default: the list controls (and the drained notice's tab
	// header) only render when the worklist is not empty.
	mineRows: [row(1)],
	mineTotal: 0,
	mineCounts: {},
	mineFacets: { reason: {}, foreign: {} },
	mineFacetsAt: NOW,
	nowTick: NOW,
	activeFilter: 'all',
	activeForeign: null,
	filterSelection: null,
	drainedNotice: false,
	mineBusy: false,
	selected: [],
	...overrides,
})

const tabTexts = (html) => buttons(html)
	.map((button) => button.text)
	.filter((text) => /\(\d+\)$/.test(text) && !/^Select /.test(text))

afterEach(() => {
	delete globalThis.__panelAxios
})

describe('tabs render from the facets payload', () => {
	it('puts All first and always visible, even when the payload is empty', async () => {
		const empty = await renderPanel(panel, baseState())
		expect(tabTexts(empty)).toContain('All (0)')

		const html = await renderPanel(panel, baseState({
			mineFacets: facets,
			mineTotal: 14,
		}))
		const tabs = tabTexts(html)
		expect(tabs[0]).toMatch(/^All\s*\(/)
	})

	it('renders known labels from the fallback map and hides zero-count tabs', async () => {
		const html = await renderPanel(panel, baseState({ mineFacets: facets }))
		const tabs = tabTexts(html)
		expect(tabs).toContain('Damaged (3)')
		expect(tabs).toContain('Failed (4)')
		expect(tabs.join(' | ')).not.toMatch(/Empty\s*\(/)
	})

	it('labels the redo bucket "Suspected foreign OCR" and humanizes unknown codes', async () => {
		const html = await renderPanel(panel, baseState({
			mineFacets: {
				reason: { redo: 7, brand_new_code: 1 },
				foreign: {},
			},
		}))
		const tabs = tabTexts(html)
		expect(tabs).toContain('Suspected foreign OCR (7)')
		expect(tabs).toContain('Brand new code (1)')
	})
})

describe('foreign-producer facet chips', () => {
	it('renders chips with label and count inside the foreign tab', async () => {
		const html = await renderPanel(panel, baseState({
			activeFilter: 'redo',
			mineFacets: facets,
		}))
		const texts = buttons(html).map((button) => button.text)
		expect(texts).toContain('GeniusScan · 71')
	})

	it('renders the "unknown" label as "Unknown producer"', async () => {
		const html = await renderPanel(panel, baseState({
			activeFilter: 'redo',
			mineFacets: facets,
		}))
		const texts = buttons(html).map((button) => button.text)
		expect(texts).toContain('Unknown producer · 2')
		expect(texts.join(' | ')).not.toContain('unknown · 2')
	})

	it('does not render foreign chips outside the foreign tab', async () => {
		const html = await renderPanel(panel, baseState({
			activeFilter: 'error',
			mineFacets: facets,
		}))
		expect(buttons(html).map((button) => button.text).join(' | ')).not.toContain('GeniusScan')
	})
})

describe('filter-based select-all', () => {
	it('sends the active filter object, not the visible ids, and shows the server count', async () => {
		const calls = installApi({
			list: {
				rows: [row(1)],
				total: 71,
				facets,
			},
		})
		const vm = makeVm(panel, baseState({
			activeFilter: 'redo',
			activeForeign: 'GeniusScan',
			pathQuery: 'Scans',
			mineRows: [row(1)],
			mineTotal: 71,
			mineFacets: facets,
		}))
		vm.loadMine = async () => {}
		vm.refresh = async () => {}

		vm.selectAllMatching()
		const selection = vm.filterSelection
		expect(selection).toEqual({
			reason: 'redo',
			foreign_source: 'GeniusScan',
			q: 'Scans',
		})

		await vm.bulkRetryFilter()
		const retry = calls.find((call) => call.method === 'post' && call.url.endsWith('/mine/retry'))
		expect(retry).toBeTruthy()
		expect(retry.body).toEqual({
			filter: { reason: 'redo', foreign_source: 'GeniusScan', q: 'Scans' },
		})
		expect(retry.body.ids).toBeUndefined()

		const html = await renderPanel(panel, baseState({
			activeFilter: 'redo',
			activeForeign: 'GeniusScan',
			mineFacets: facets,
			mineTotal: 71,
			mineRows: [row(1)],
			filterSelection: selection,
		}))
		const texts = buttons(html).map((button) => button.text)
		expect(texts).toContain('Retry 71')
		expect(html).toContain('71 selected')
	})

	it('omits q when no path search is active', () => {
		installApi()
		const vm = makeVm(panel, baseState({
			activeFilter: 'redo',
			activeForeign: 'GeniusScan',
			pathQuery: '',
			mineFacets: facets,
		}))
		vm.selectAllMatching()
		expect(vm.filterSelection).toEqual({ reason: 'redo', foreign_source: 'GeniusScan' })
	})
})

describe('stale counts disable bulk actions', () => {
	it('disables the bulk buttons when the counts are older than the poll window', async () => {
		installApi()
		const selection = {
			mineRows: [row(1)],
			selected: ['ledger-1'],
			mineFacets: facets,
		}
		const fresh = await renderPanel(panel, baseState({
			...selection,
			mineFacetsAt: NOW,
			nowTick: NOW + 4000,
		}))
		const freshBar = buttons(fresh).filter((button) => /^(Retry|Delete) 1$/.test(button.text))
		expect(freshBar.length).toBeGreaterThan(0)
		expect(freshBar.every((button) => !button.disabled)).toBe(true)

		const stale = await renderPanel(panel, baseState({
			...selection,
			mineFacetsAt: NOW,
			nowTick: NOW + 6000,
		}))
		const staleBar = buttons(stale).filter((button) => /^(Retry|Delete) 1$/.test(button.text))
		expect(staleBar.length).toBeGreaterThan(0)
		expect(staleBar.every((button) => button.disabled)).toBe(true)
	})

	it('disables the filter retry while counts are stale', async () => {
		installApi()
		const html = await renderPanel(panel, baseState({
			activeFilter: 'redo',
			activeForeign: 'GeniusScan',
			mineFacets: facets,
			mineTotal: 71,
			filterSelection: { reason: 'redo', foreign_source: 'GeniusScan' },
			mineFacetsAt: NOW,
			nowTick: NOW + 6000,
		}))
		const retry = buttons(html).find((button) => button.text === 'Retry 71')
		expect(retry).toBeTruthy()
		expect(retry.disabled).toBe(true)
	})
})

describe('drained active tab', () => {
	it('falls back to All with an empty-state message after the bucket empties', async () => {
		const drained = {
			rows: [],
			total: 0,
			facets: {
				reason: { error: 4 },
				foreign: {},
			},
		}
		installApi({ list: drained })
		const vm = makeVm(panel, baseState({
			activeFilter: 'redo',
			mineFacets: facets,
		}))
		await vm.loadMine()

		expect(vm.activeFilter).toBe('all')
		expect(vm.drainedNotice).toBe(true)

		const html = await renderPanel(panel, baseState({
			activeFilter: vm.activeFilter,
			drainedNotice: vm.drainedNotice,
			mineFacets: drained.facets,
			mineRows: [],
			mineTotal: 0,
		}))
		expect(html).toContain('Nothing left in this group.')
	})
})

describe('retry payloads carry the row origin', () => {
	it('per-row retry sends a tagged {id, origin}, not a bare id', async () => {
		const calls = installApi({
			list: { rows: [row(7827, { origin: 'ledger' })], total: 1, facets },
		})
		const vm = makeVm(panel, baseState({
			mineRows: [row(7827, { origin: 'ledger' })],
		}))
		vm.loadMine = async () => {}
		vm.refresh = async () => {}

		await vm.retry(vm.mineRows[0])
		const req = calls.find((call) => call.method === 'post' && call.url.endsWith('/mine/retry'))
		expect(req.body).toEqual({ ids: [{ id: 7827, origin: 'ledger' }] })
	})

	it('bulk retry maps every selected row to a tagged {id, origin}', async () => {
		const calls = installApi({
			list: {
				rows: [row(1, { origin: 'ledger' }), row(2, { origin: 'job' })],
				total: 2,
				facets,
			},
		})
		const vm = makeVm(panel, baseState({
			mineRows: [row(1, { origin: 'ledger' }), row(2, { origin: 'job' })],
			selected: ['ledger-1', 'job-2'],
		}))
		vm.loadMine = async () => {}
		vm.refresh = async () => {}

		await vm.bulkRetry()
		const req = calls.find((call) => call.method === 'post' && call.url.endsWith('/mine/retry'))
		expect(req.body).toEqual({
			ids: [
				{ id: 1, origin: 'ledger' },
				{ id: 2, origin: 'job' },
			],
		})
	})
})
