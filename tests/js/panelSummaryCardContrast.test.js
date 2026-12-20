import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { contrastRatio } from './utils/contrast.js'

/**
 * Pairing table for the panel summary cards.
 *
 * Token values are what Nextcloud theming actually resolves (see
 * `apps/theming/lib/Themes/DarkTheme.php` and the NC 35 dev docs):
 * the fills are tone-tinted, and the designed ink is the paired
 * `--color-*-text` token — NOT plain black/white. The old hardcoded
 * inks failed two combos outright:
 *   bright green #D8F3DA + #fff  → 1.18:1 (invisible)
 *   dark yellow #3D3010 + #000   → 1.63:1 (invisible)
 */
const WCAG_AA = 4.5

// [label, fill, ink]
const tokenPairs = [
	['bright warning', '#FFEEC5', '#664700'],
	['dark warning', '#3D3010', '#FFEEC5'],
	['bright clear', '#D8F3DA', '#005416'],
	['dark clear', '#11321A', '#D5F2DC'],
	['bright warning hover', '#ffe4a1', '#664700'],
	['bright clear hover', '#bdebc0', '#005416'],
	['dark warning hover', '#5c4a1d', '#FFEEC5'],
	['dark clear hover', '#1b4a27', '#D5F2DC'],
]

// The CSS fallbacks (used when a theme token is missing) must pair on their own.
const fallbackPairs = [
	['fallback warning', '#ffd28f', '#3d2b00'],
	['fallback clear', '#d8f3da', '#005416'],
	['fallback warning hover', '#eec36b', '#3d2b00'],
	['fallback clear hover', '#c2e6cb', '#005416'],
]

describe('summary card ink contrast', () => {
	it.each(tokenPairs)('%s passes WCAG AA', (_label, fill, ink) => {
		expect(contrastRatio(ink, fill)).toBeGreaterThanOrEqual(WCAG_AA)
	})

	it.each(fallbackPairs)('%s passes WCAG AA', (_label, fill, ink) => {
		expect(contrastRatio(ink, fill)).toBeGreaterThanOrEqual(WCAG_AA)
	})

	// Regression guards: the old hardcoded inks must stay out of the CSS.
	it('old inks fail the tinted fills (why the fix exists)', () => {
		expect(contrastRatio('#ffffff', '#D8F3DA')).toBeLessThan(WCAG_AA)
		expect(contrastRatio('#000000', '#3D3010')).toBeLessThan(WCAG_AA)
	})

	it('Panel.vue no longer hardcodes black/white card inks', () => {
		const css = readFileSync(resolve(__dirname, '../../src/Panel.vue'), 'utf8')
		const cardRules = css.slice(css.indexOf('.ocrflow-panel__summary-card--warning,'))
		expect(cardRules).not.toMatch(/color:\s*#000;/)
		expect(cardRules).not.toMatch(/color:\s*#fff;/)
		expect(cardRules).toMatch(/color:\s*var\(--color-warning-text/)
		expect(cardRules).toMatch(/color:\s*var\(--color-success-text/)
	})
})
