// The translation stand-in: fills {placeholders} and keeps the source string.
export function t(app, text, params) {
	return String(text).replace(/\{(\w+)\}/g, (match, key) => (
		params && params[key] !== undefined ? String(params[key]) : match
	))
}
