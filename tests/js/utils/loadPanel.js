// Load the real Panel.vue into vitest without a bundler: compile its script +
// template with @vue/compiler-sfc, rewrite the imports to absolute module URLs
// (component imports become the SSR stubs), and import the result. Tests can
// then call the component's own methods/computed and render its template.
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'

const here = fileURLToPath(new URL('.', import.meta.url))
const worktree = resolve(here, '../../..')
const PANEL = resolve(worktree, 'src/Panel.vue')
const url = (path) => pathToFileURL(path).href
const local = (path) => url(resolve(worktree, path))

let cached = null

export async function loadPanel() {
	if (cached) {
		return cached
	}
	const source = readFileSync(PANEL, 'utf8')
	const { descriptor, errors } = parse(source, { filename: PANEL })
	if (errors.length) {
		throw errors[0]
	}
	const compiled = compileScript(descriptor, { id: 'ocrflow-panel-test' })
	let code = compiled.content
	const require = createRequire(import.meta.url)
	const vue = url(require.resolve('vue'))
	code = code.replace(/\bfrom\s+(['"])vue\1/g, `from '${vue}'`)
	code = code.replace(/(['"])\.\/lib\/worklist\.js\1/g, `'${local('src/lib/worklist.js')}'`)
	code = code.replace(/(['"])@nextcloud\/axios\1/g, `'${url(resolve(here, 'panelAxios.js'))}'`)
	code = code.replace(/(['"])@nextcloud\/l10n\1/g, `'${url(resolve(here, 'panelL10n.js'))}'`)
	const names = []
	code = code.replace(
		/^import\s+(\w+)\s+from\s+['"](?:\.\/components\/|@nextcloud\/vue\/components\/)[\w-]+(?:\.vue)?['"];?\s*$/gm,
		(match, name) => {
			names.push(name)
			return `const ${name} = __panelStubs.${name}`
		},
	)
	if (names.length) {
		code = `import __panelStubs from '${url(resolve(here, 'panelStubs.js'))}'\n${code}`
	}
	// Options API: the template compiles to its own render function.
	const template = compileTemplate({
		source: descriptor.template.content,
		filename: PANEL,
		id: 'ocrflow-panel-test',
		compilerOptions: { mode: 'module', prefixIdentifiers: true },
	})
	let renderCode = template.code.replace(/\bfrom\s+(['"])vue\1/g, `from '${vue}'`)
	renderCode = 'export { render }\n'
		+ renderCode.replace(/\breturn\s+function\s+render\b/, 'const render = function render')
	const dir = mkdtempSync(join(tmpdir(), 'ocrflow-panel-'))
	writeFileSync(join(dir, 'Panel.script.mjs'), code)
	writeFileSync(join(dir, 'Panel.render.mjs'), renderCode)
	const index = join(dir, 'Panel.compiled.mjs')
	writeFileSync(index, [
		`import component from './Panel.script.mjs'`,
		`import { render } from './Panel.render.mjs'`,
		`component.render = render`,
		`export default component`,
	].join('\n'))
	const module = await import(url(index))
	cached = module.default
	return cached
}

// A stand-in component instance: data fields, methods bound to the state, and
// computed getters re-evaluated against it — enough to drive the component's
// own code the way Vue would.
export function makeVm(component, overrides = {}) {
	const state = { ...component.data(), ...overrides }
	for (const [name, fn] of Object.entries(component.methods ?? {})) {
		state[name] = fn.bind(state)
	}
	// Lifecycle hooks are not part of `methods`, but the polling lifecycle
	// specs need to drive `beforeUnmount` the way Vue does.
	for (const name of ['beforeUnmount', 'unmounted']) {
		if (typeof component[name] === 'function') {
			state[name] = component[name].bind(state)
		}
	}
	for (const [name, fn] of Object.entries(component.computed ?? {})) {
		Object.defineProperty(state, name, {
			get: fn.bind(state),
			configurable: true,
			enumerable: true,
		})
	}
	return state
}

export async function renderPanel(component, overrides = {}) {
	const app = createSSRApp({
		...component,
		data: () => ({ ...component.data(), ...overrides }),
	})
	return renderToString(app)
}

// Every <button> the template rendered, with its opening attributes and its
// text collapsed to one line.
export function buttons(html) {
	const out = []
	const re = /<button([^>]*)>([\s\S]*?)<\/button>/g
	let match
	while ((match = re.exec(html)) !== null) {
		const attrs = match[1]
		const text = match[2].replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim()
		out.push({ attrs, text, disabled: /\bdisabled\b/.test(attrs) })
	}
	return out
}
