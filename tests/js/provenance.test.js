import { describe, expect, it } from 'vitest'
import { detailLines } from '../../src/lib/provenance.js'

describe('detailLines', () => {
	it('turns a multi-line tooltip into separate lines', () => {
		expect(detailLines('Versions: 3.16.0 (2289)\n3.15.0 (357)')).toEqual([
			'Versions: 3.16.0 (2289)',
			'3.15.0 (357)',
		])
	})

	it('returns no lines for a missing title', () => {
		expect(detailLines(null)).toEqual([])
	})
})
