// Minimal SSR stubs for the Nextcloud components Panel.vue imports. The panel
// specs render the real component tree; these only make the controls visible
// as text and disabled attributes in the HTML the tests assert against.
import { h } from 'vue'

export const NcButton = {
	name: 'NcButton',
	props: ['disabled', 'pressed', 'variant', 'type', 'title'],
	setup(props, { slots, attrs }) {
		return () => h('button', {
			'data-stub': 'NcButton',
			disabled: props.disabled ? '' : undefined,
			'aria-pressed': props.pressed ? 'true' : 'false',
			...attrs,
		}, slots.default?.())
	},
}

export const NcCheckboxRadioSwitch = {
	name: 'NcCheckboxRadioSwitch',
	props: ['checked', 'type', 'disabled'],
	setup(props, { slots, attrs }) {
		return () => h('label', { 'data-stub': 'NcCheckboxRadioSwitch', ...attrs }, slots.default?.())
	},
}

export const NcTextField = {
	name: 'NcTextField',
	props: ['modelValue', 'label', 'placeholder', 'disabled', 'type', 'min', 'max'],
	setup(props, { attrs }) {
		return () => h('input', {
			'data-stub': 'NcTextField',
			value: props.modelValue,
			'aria-label': props.label,
			placeholder: props.placeholder,
			disabled: props.disabled ? '' : undefined,
			...attrs,
		})
	},
}

export const NcNoteCard = {
	name: 'NcNoteCard',
	props: ['type'],
	setup(props, { slots, attrs }) {
		return () => h('div', { 'data-stub': 'NcNoteCard', ...attrs }, slots.default?.())
	},
}

export const NcDialog = {
	name: 'NcDialog',
	props: ['name', 'message', 'buttons'],
	setup() {
		return () => h('div', { 'data-stub': 'NcDialog' })
	},
}

export const FileRows = {
	name: 'FileRows',
	props: ['rows', 'selection', 'retrying', 'busy'],
	setup() {
		return () => h('div', { 'data-stub': 'FileRows' })
	},
}

export const GroupBars = {
	name: 'GroupBars',
	props: ['rows', 'hideEmpty'],
	setup() {
		return () => h('div', { 'data-stub': 'GroupBars' })
	},
}

export default {
	FileRows,
	GroupBars,
	NcButton,
	NcCheckboxRadioSwitch,
	NcDialog,
	NcNoteCard,
	NcTextField,
}
