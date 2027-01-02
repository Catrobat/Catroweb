import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

// Resolve Vite-only asset imports and skip the API client in Node.
const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (/\.(css|svg)$|ApiHelper$/.test(specifier)) {
      return {
        url: 'data:text/javascript,export default ""; export const ApiFetch = undefined',
        format: 'module',
        shortCircuit: true,
      }
    }
    const path = specifier === '../Components/HtmlEscape' ? `${specifier}.js` : specifier
    return { ...next(path, context), format: 'module' }
  },
})

let initialize
globalThis.document = {
  addEventListener(event, callback) {
    assert.equal(event, 'DOMContentLoaded')
    initialize = callback
  },
}
await import('../../assets/Project/CodeStatisticsInline.js')
delete globalThis.document
hooks.deregister()

test('the Code Statistics toggle changes aria-expanded but not the arrow icon', async (t) => {
  let click
  const toggle = {
    addEventListener: (_event, callback) => (click = callback),
    querySelector: () => chevron,
    setAttribute(name, value) {
      this[name] = value
    },
  }
  const classes = new Set(['d-none'])
  const chevron = { textContent: 'expand_more' }
  const elements = {
    'code-statistics-inline': { dataset: {}, classList: { remove() {} } },
    'code-stats-panel': {
      classList: {
        contains: (name) => classes.has(name),
        add: (name) => classes.add(name),
        remove: (name) => classes.delete(name),
      },
    },
    'code-stats-toggle': toggle,
  }
  globalThis.document = { getElementById: (id) => elements[id] }
  t.after(() => delete globalThis.document)

  initialize()
  await click()
  assert.equal(toggle['aria-expanded'], 'true')
  assert.equal(chevron.textContent, 'expand_more')
  await click()
  assert.equal(toggle['aria-expanded'], 'false')
  assert.equal(chevron.textContent, 'expand_more')
})
