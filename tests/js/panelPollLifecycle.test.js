// Polling and load-mine lifecycle regressions.
//
// The panel polls every 5 s, rolls the worklist under an open attention
// section, and reloads on tab/search changes. A slow answer must never stack
// a second request behind it, outlive its filter, or write state after the
// component is gone. These specs drive the real Panel.vue with deferred
// axios answers and pin the cancellation contract.

import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { loadPanel, makeVm } from './utils/loadPanel.js'

const panel = await loadPanel()

const row = (id, overrides = {}) => ({
	id,
	origin: 'ledger',
	path: `/alice/files/Scans/${id}.pdf`,
	retryable: true,
	code: 'redo',
	...overrides,
})

const statusData = () => ({
	ocs: {
		data: {
			queue: {},
			blocks: [],
			summary: { attention: 0, not_processed: 0, processed: 0 },
			views: {},
			process: {},
		},
	},
})

const mineData = (rows, extra = {}) => ({
	ocs: {
		data: {
			rows,
			total: rows.length,
			counts: {},
			facets: { reason: {}, foreign: {} },
			...extra,
		},
	},
})

function deferred() {
	let resolve
	let reject
	const promise = new Promise((res, rej) => {
		resolve = res
		reject = rej
	})
	return { promise, resolve, reject }
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

const baseState = (overrides = {}) => ({
	attentionOpen: false,
	mineLoaded: true,
	mineRows: [],
	mineTotal: 0,
	mineCounts: {},
	mineFacets: { reason: {}, foreign: {} },
	mineFacetsAt: Date.now(),
	nowTick: Date.now(),
	activeFilter: 'all',
	activeForeign: null,
	pathQuery: '',
	selected: [],
	...overrides,
})

let originalDocument
let originalWindow

beforeEach(() => {
	originalDocument = globalThis.document
	originalWindow = globalThis.window
	globalThis.document = {
		visibilityState: 'visible',
		addEventListener() {},
		removeEventListener() {},
	}
	globalThis.window = {
		setInterval: () => 1,
		clearInterval() {},
		setTimeout,
		clearTimeout,
	}
})

afterEach(() => {
	globalThis.document = originalDocument
	globalThis.window = originalWindow
	delete globalThis.__panelAxios
})

/**
 * Fake axios whose /status and /mine calls each return a fresh deferred, so a
 * test can decide exactly when (and in what order) answers land.
 */
function installDeferredApi() {
	const statusCalls = []
	const mineCalls = []
	globalThis.__panelAxios = {
		get: (url, config) => {
			const d = deferred()
			if (url.includes('/mine')) {
				mineCalls.push({ url, config, ...d })
			} else if (url.includes('/status')) {
				statusCalls.push({ url, config, ...d })
			}
			return d.promise
		},
		post: async () => ({ data: { ocs: { data: {} } } }),
		delete: async () => ({ data: { ocs: { data: {} } } }),
		put: async () => ({ data: {} }),
	}
	return { statusCalls, mineCalls }
}

const resolveMine = (call, rows, extra) => call.resolve({ data: mineData(rows, extra) })
const resolveStatus = (call, data = statusData()) => call.resolve({ data })

describe('poll overlap guard', () => {
	it('does not start a second status request while one is in flight', async () => {
		const { statusCalls } = installDeferredApi()
		const vm = makeVm(panel, baseState())

		const first = vm.poll()
		await flush()
		expect(statusCalls.length).toBe(1)

		// A second tick (or a visibility catch-up) while the first is still
		// waiting must be a no-op, not a stacked request.
		await vm.poll()
		expect(statusCalls.length).toBe(1)

		resolveStatus(statusCalls[0])
		await first

		const next = vm.poll()
		await flush()
		expect(statusCalls.length).toBe(2)
		resolveStatus(statusCalls[1])
		await next
	})

	it('keeps a failing or slow poll from blocking the next tick forever', async () => {
		const { statusCalls } = installDeferredApi()
		const vm = makeVm(panel, baseState())

		const first = vm.poll()
		await flush()
		statusCalls[0].reject(new Error('blip'))
		await first

		vm.poll()
		await flush()
		expect(statusCalls.length).toBe(2)
		statusCalls[1].resolve({ data: statusData() })
	})
})

describe('visibility catch-up', () => {
	it('does not poll while hidden and does not stack catch-up polls on return', async () => {
		const { statusCalls } = installDeferredApi()
		const vm = makeVm(panel, baseState())

		globalThis.document.visibilityState = 'hidden'
		vm.onVisibilityChange()
		expect(statusCalls.length).toBe(0)

		globalThis.document.visibilityState = 'visible'
		vm.onVisibilityChange()
		await flush()
		expect(statusCalls.length).toBe(1)

		// A second visibility event (or the interval tick) while the catch-up
		// poll is still waiting must not add a request.
		vm.onVisibilityChange()
		await flush()
		expect(statusCalls.length).toBe(1)

		resolveStatus(statusCalls[0])
		await flush()
	})
})

describe('loadMine cancellation and sequencing', () => {
	it('aborts the previous /mine request when a new load starts', async () => {
		const { mineCalls } = installDeferredApi()
		const vm = makeVm(panel, baseState())
		vm.pathQuery = 'Scans'

		const oldLoad = vm.loadMine()
		await flush()
		expect(mineCalls.length).toBe(1)
		expect(mineCalls[0].config?.signal).toBeTruthy()

		vm.pathQuery = 'Other'
		const newLoad = vm.loadMine()
		await flush()
		expect(mineCalls.length).toBe(2)
		expect(mineCalls[0].config.signal.aborted).toBe(true)
		expect(mineCalls[1].config.signal.aborted).toBe(false)

		resolveMine(mineCalls[1], [row(2)])
		await newLoad
		expect(vm.mineRows.map((r) => r.id)).toEqual([2])

		// The aborted answer may still settle (fake axios ignores the signal);
		// its rows must not overwrite the newer filter's result.
		resolveMine(mineCalls[0], [row(1)])
		await oldLoad
		expect(vm.mineRows.map((r) => r.id)).toEqual([2])
	})

	it('ignores a stale response even when the old request ignores abort', async () => {
		const { mineCalls } = installDeferredApi()
		const vm = makeVm(panel, baseState())

		const first = vm.loadMine()
		await flush()
		const second = vm.loadMine()
		await flush()

		resolveMine(mineCalls[1], [row(20)], { total: 1 })
		await second
		resolveMine(mineCalls[0], [row(10)], { total: 1 })
		await first

		expect(vm.mineRows.map((r) => r.id)).toEqual([20])
		expect(vm.mineTotal).toBe(1)
	})

	it('a stale failure cannot clear the newer rows', async () => {
		const { mineCalls } = installDeferredApi()
		const vm = makeVm(panel, baseState())

		const first = vm.loadMine()
		await flush()
		const second = vm.loadMine()
		await flush()

		resolveMine(mineCalls[1], [row(20)])
		await second

		mineCalls[0].reject({ message: 'old boom' })
		await first

		expect(vm.mineRows.map((r) => r.id)).toEqual([20])
		expect(vm.mineLoadError).toBe('')
	})
})

describe('pagination interactions', () => {
	it('applies an append page into the current rows', async () => {
		const { mineCalls } = installDeferredApi()
		const vm = makeVm(panel, baseState({
			mineRows: [row(1), row(2)],
			mineTotal: 3,
			mineNextOffset: 2,
			mineLoaded: true,
		}))

		const more = vm.loadMore()
		await flush()
		expect(mineCalls.length).toBe(1)
		expect(mineCalls[0].url).toContain('offset=2')

		resolveMine(mineCalls[0], [row(3)])
		await more
		expect(vm.mineRows.map((r) => r.id)).toEqual([1, 2, 3])
	})

	it('drops an in-flight append when a fresh load starts a new generation', async () => {
		const { mineCalls } = installDeferredApi()
		const vm = makeVm(panel, baseState({
			mineRows: [row(1), row(2)],
			mineTotal: 3,
			mineNextOffset: 2,
			mineLoaded: true,
		}))

		const more = vm.loadMore()
		await flush()
		expect(mineCalls.length).toBe(1)

		// The filter changed while "Show more" was in flight: the page belongs
		// to the old list and must neither survive nor merge into the new one.
		vm.pathQuery = 'Other'
		const fresh = vm.loadMine()
		await flush()
		expect(mineCalls.length).toBe(2)
		expect(mineCalls[0].config.signal.aborted).toBe(true)

		resolveMine(mineCalls[1], [row(9)], { total: 1 })
		await fresh
		resolveMine(mineCalls[0], [row(3)])
		await more

		expect(vm.mineRows.map((r) => r.id)).toEqual([9])
	})
})

describe('unmount lifecycle', () => {
	it('aborts an in-flight /mine request and ignores its reply', async () => {
		const { mineCalls } = installDeferredApi()
		const vm = makeVm(panel, baseState({ mineRows: [row(1)] }))
		const pending = vm.loadMine()
		await flush()
		expect(mineCalls[0].config.signal.aborted).toBe(false)

		vm.beforeUnmount()
		expect(mineCalls[0].config.signal.aborted).toBe(true)

		resolveMine(mineCalls[0], [row(7)])
		await pending
		expect(vm.mineRows.map((r) => r.id)).toEqual([1])
	})

	it('ignores a status reply that lands after unmount', async () => {
		const { statusCalls } = installDeferredApi()
		const vm = makeVm(panel, baseState())
		const pending = vm.poll()
		await flush()

		vm.beforeUnmount()
		resolveStatus(statusCalls[0], {
			ocs: {
				data: {
					queue: {},
					blocks: [],
					summary: { attention: 99, not_processed: 0, processed: 0 },
					views: {},
					process: {},
				},
			},
		})
		await pending
		expect(vm.summary.attention).toBe(0)
	})

	it('does not load the worklist from a poll after unmount', async () => {
		const { statusCalls, mineCalls } = installDeferredApi()
		const vm = makeVm(panel, baseState({ attentionOpen: true }))
		const pending = vm.poll()
		await flush()

		vm.beforeUnmount()
		resolveStatus(statusCalls[0])
		await pending
		expect(mineCalls.length).toBe(0)
	})
})
