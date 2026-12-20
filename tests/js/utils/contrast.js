/**
 * WCAG 2.x relative luminance and contrast ratio for sRGB hex colors.
 * Pure helpers so tests can pin the pairing table for the panel's
 * tinted summary cards (see .hermes/plans/2026-12-20_030000-panel-card-ink-contrast.md).
 */

/** @param {string} hex - '#rrggbb' or 'rrggbb' */
export function relativeLuminance(hex) {
	const h = hex.replace('#', '')
	const channels = [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16) / 255)
	const linear = (c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4)
	const [r, g, b] = channels.map(linear)
	return 0.2126 * r + 0.7152 * g + 0.0722 * b
}

/** @param {string} fg @param {string} bg - contrast ratio, 1..21 */
export function contrastRatio(fg, bg) {
	const a = relativeLuminance(fg)
	const b = relativeLuminance(bg)
	const [light, dark] = a >= b ? [a, b] : [b, a]
	return (light + 0.05) / (dark + 0.05)
}
