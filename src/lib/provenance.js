// One tooltip string can carry several independent facts. The component
// renders each line separately so the popover does not rely on native
// title-attribute newline behaviour.
export function detailLines(title) {
	return typeof title === 'string'
		? title.split('\n').map((line) => line.trim()).filter((line) => line !== '')
		: []
}
