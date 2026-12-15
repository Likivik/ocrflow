// The worklist's pure core: paging, merging and the query shape.
//
// The section lied about its own size three ways before this existed. These
// few functions are the arithmetic behind every number on that screen, so
// they are the part worth pinning: dedupe, offset math, query shape.

import { describe, expect, it } from 'vitest'
import { blockOfCode, groupOfRow, mergePages, nextOffset, pageQuery, queueNote, rowKey, topFolder } from '../../src/lib/worklist.js'

const row = (id, origin = 'job') => ({ id, origin, path: 'alice/files/' + origin + '-' + id + '.pdf' })

describe('rowKey', () => {
	it('keeps the two facts about one file apart', () => {
		expect(rowKey(row(5, 'job'))).not.toBe(rowKey(row(5, 'ledger')))
	})
})

describe('pageQuery', () => {
	it('always sends limit and offset', () => {
		expect(pageQuery({ limit: 50, offset: 100 })).toBe('limit=50&offset=100')
	})

	it('sends bucket and q to the server, never filters locally', () => {
		expect(pageQuery({ limit: 50, offset: 0, bucket: 'redo', q: '2019' })).toBe('limit=50&offset=0&bucket=redo&q=2019')
	})

	it('omits the all chip and an empty search', () => {
		expect(pageQuery({ limit: 50, offset: 0, bucket: 'all', q: '' })).toBe('limit=50&offset=0')
	})
})

describe('mergePages', () => {
	it('appends a fetched page and drops a row the server sent twice', () => {
		const shown = [row(1), row(2)]
		const fetched = [row(2), row(3)]
		expect(mergePages(shown, fetched).map(rowKey)).toEqual(['job:1', 'job:2', 'job:3'])
	})

	it('keeps both facts about one file', () => {
		const merged = mergePages([row(5, 'job')], [row(5, 'ledger')])
		expect(merged.map(rowKey)).toEqual(['job:5', 'ledger:5'])
	})
})

describe('nextOffset', () => {
	it('is where the shown rows end', () => {
		expect(nextOffset(25, 30)).toBe(25)
	})

	it('is null when the world is shown', () => {
		expect(nextOffset(30, 30)).toBeNull()
		expect(nextOffset(0, 0)).toBeNull()
	})
})

describe('queueNote', () => {
	const t = (text, params) => text.replace('{count}', String(params?.count ?? ''))

	it('says nothing is waiting when the queue and attention are empty', () => {
		expect(queueNote(0, 0, t)).toBe('Nothing is waiting.')
	})

	it('speaks only for the queue: stopped files belong to the error block and the attention header', () => {
		expect(queueNote(0, 1, t)).toBe('Nothing is waiting.')
		expect(queueNote(0, 71, t)).toBe('Nothing is waiting.')
	})

	it('stays quiet while work is queued', () => {
		expect(queueNote(3, 0, t)).toBe('')
	})
})

describe('blockOfCode', () => {
	it('mirrors the server: no code means read, anything unknown means error', () => {
		expect(blockOfCode('')).toBe('read')
		expect(blockOfCode('skip_ocred_by_ocrflow')).toBe('read')
		expect(blockOfCode('skip_text_native')).toBe('born_digital')
		expect(blockOfCode('skip_classifier_says_photo')).toBe('image')
		expect(blockOfCode('skip_ocred_by_ocrflow_found_nothing')).toBe('no_text')
		expect(blockOfCode('skip_produced_by_ocrflow')).toBe('produced')
		expect(blockOfCode('skip_file_type_unsupported')).toBe('error')
		expect(blockOfCode('error_provider_timed_out')).toBe('error')
		expect(blockOfCode('something_this_version_never_saw')).toBe('error')
	})
})

describe('topFolder', () => {
	it('answers the first folder, or the root marker for loose files', () => {
		expect(topFolder('Scans/2026/scan.pdf')).toBe('Scans')
		expect(topFolder('Work/Scans/a.pdf')).toBe('Work')
		expect(topFolder('loose.pdf')).toBe('(root)')
		expect(topFolder('')).toBe('(root)')
	})
})

describe('groupOfRow', () => {
	const row = (path, code) => ({ path, code })

	it('groups attention rows by outcome through their code', () => {
		expect(groupOfRow(row('Scans/a.pdf', 'error_file_broken'), 'outcome')).toBe('error')
	})

	it('groups by the folder the file lives in', () => {
		expect(groupOfRow(row('Work/Scans/a.pdf', 'error_file_broken'), 'folder')).toBe('Work')
		expect(groupOfRow(row('loose.pdf', 'error_file_broken'), 'folder')).toBe('(root)')
	})

	it('knows attention rows are all handled the same way: nothing was added', () => {
		expect(groupOfRow(row('Scans/a.pdf', 'error_file_broken'), 'how')).toBe('none')
	})

	it('maps a failed read to an unknown source', () => {
		expect(groupOfRow(row('Scans/a.pdf', 'error_file_broken'), 'source')).toBe('unknown')
	})

	it('answers null for facets the rows cannot know, like the reader', () => {
		expect(groupOfRow(row('Scans/a.pdf', 'error_file_broken'), 'engine')).toBeNull()
	})
})
