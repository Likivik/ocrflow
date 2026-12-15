// The worklist's pure core: paging, merging and the query shape.
//
// Everything here is arithmetic over rows the server already ordered — kept
// out of the Vue component so it can be tested, and so the component cannot
// quietly re-invent paging math that disagrees with the server.

/**
 * One row's identity. The server serves two facts about one file (a failed
 * job and a worth-redoing file) as two rows with different origins — the key
 * is the pair, so both survive a merge while a true duplicate does not.
 */
export function rowKey(row) {
	return `${row?.origin ?? ''}:${row?.id ?? ''}`
}

/**
 * The query for one page. `bucket` and `q` ride to the server: a filter that
 * only hides rows client-side makes the chips count a page while the heading
 * counts the world.
 */
export function pageQuery(state) {
	const params = new URLSearchParams()
	params.set('limit', String(Math.max(1, Number(state?.limit) || 50)))
	params.set('offset', String(Math.max(0, Number(state?.offset) || 0)))
	if (state?.bucket && state.bucket !== 'all') {
		params.set('bucket', String(state.bucket))
	}
	if (state?.q) {
		params.set('q', String(state.q))
	}
	return params.toString()
}

/**
 * Append a fetched page to what is already shown, dropping any row the
 * server sent twice (a row that changed sides between two fetches). Order is
 * the server's; this never sorts.
 */
export function mergePages(previous, next) {
	const seen = new Set()
	const rows = []
	for (const row of [...(previous ?? []), ...(next ?? [])]) {
		const key = rowKey(row)
		if (seen.has(key)) {
			continue
		}
		seen.add(key)
		rows.push(row)
	}
	return rows
}

/**
 * Where the next page starts, or null when the list is fully shown. The
 * offset is the number loaded, because the server's order is total: the
 * first `loaded` rows of the world are exactly what is on the screen.
 */
export function nextOffset(loaded, total) {
	const shown = Number(loaded) || 0
	const whole = Number(total) || 0
	return shown > 0 && shown < whole ? shown : null
}

/**
 * The sentence under the Queue heading.
 *
 * Zero queue counters are good news only when nothing stopped. When attention
 * is non-zero the screen must say why the empty queue still has work: the
 * file is terminal, not waiting. The translator is injected so this stays a
 * pure function and the strings still go through the app's l10n.
 */
export function queueNote(queueTotal, attention, t = (text) => text) {
	const queue = Number(queueTotal) || 0
	if (queue > 0) {
		return ''
	}
	// Stopped files are not named here on purpose: the error block and the
	// attention header own that number, and one count must have one home.
	return t('Nothing is waiting.')
}

// The client-side mirror of OutcomeCatalog::blockOf(): which summary block a
// ledger code belongs to. No code means the file was simply read; a code this
// version has never seen behaves like every other failure — 'error'.
const CODE_BLOCKS = {
	skip_text_native: 'born_digital',
	skip_classifier_says_photo: 'image',
	skip_ocred_by_ocrflow: 'read',
	skip_ocred_by_ocrflow_found_nothing: 'no_text',
	skip_produced_by_ocrflow: 'produced',
	skip_file_type_unsupported: 'error',
}

export function blockOfCode(code) {
	const canonical = (code ?? '').toString()
	if (canonical === '') {
		return 'read'
	}
	return CODE_BLOCKS[canonical] ?? 'error'
}

// The folder a row is grouped under: the first path segment, or the root
// marker the server uses for files sitting directly in the user's root.
export function topFolder(path) {
	const value = (path ?? '').toString()
	const slash = value.indexOf('/')
	if (slash <= 0) {
		return '(root)'
	}
	return value.slice(0, slash)
}

/**
 * Which group of a facet an attention row belongs to, or null when the rows
 * cannot know — a failed row never recorded a reader, so the Reader facet
 * offers nothing to filter by. Attention rows are all failures: their outcome
 * is always the error block, their handling is always "no OCR text", and
 * their source is always unknown.
 */
export function groupOfRow(row, facet) {
	switch (facet) {
		case 'outcome':
			return blockOfCode(row?.code)
		case 'how':
			return 'none'
		case 'source':
			return 'unknown'
		case 'folder':
			return topFolder(row?.path)
		default:
			return null
	}
}
