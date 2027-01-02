import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'
import { setTimeout as sleep } from 'node:timers/promises'

const module = (source) => ({
  url: `data:text/javascript,${encodeURIComponent(source)}`,
  format: 'module',
  shortCircuit: true,
})

const stubs = new Map([
  ['sweetalert2', 'export default { fire: async (options) => globalThis.onDialog(options) }'],
  ['bootstrap', 'export class Modal {}; export class Tab {}'],
])

// Resolve extensionless imports as Vite does; stub styles, web components and the snackbar (recorded).
registerHooks({
  resolve(specifier, context, next) {
    if (stubs.has(specifier)) return module(stubs.get(specifier))
    if (specifier.endsWith('.css') || specifier.startsWith('@material/')) return module('')
    if (specifier.endsWith('/Layout/Snackbar')) {
      return module(
        'export const SnackbarDuration = { short: 4500, long: 7500, error: 10000 }\n' +
          'export function showSnackbar(id, text, duration) { globalThis.snackbars.push({ id, text, duration }) }',
      )
    }
    const path = /^\.\.?\//.test(specifier) && !/\.m?js$/.test(specifier) ? '.js' : ''
    const resolved = next(specifier + path, context)
    return resolved.url.includes('/assets/') ? { ...resolved, format: 'module' } : resolved
  },
})

let dialogs
let fetches
const elements = {}
const page = []

globalThis.snackbars = []
globalThis.onDialog = (options) => {
  dialogs.push(options)
  return { isConfirmed: true, value: true }
}
globalThis.globalConfiguration = { messages: {} }
globalThis.window = {
  fetch: async (url, init) => {
    fetches.push({ url, init })
    return new Response(null, { status: 204 })
  },
}
globalThis.fetch = (...args) => globalThis.window.fetch(...args)
globalThis.document = {
  addEventListener: (type, listener) => {
    if (type === 'DOMContentLoaded') page.push(listener)
  },
  getElementById: (id) => elements[id] ?? null,
  querySelector: (selector) => elements[selector] ?? null,
}

await import('../../assets/Project/Project.js')

function setup(notForKids) {
  let click
  const item = {
    dataset: {
      projectId: '1',
      notForKids: String(notForKids),
      transModeratorLocked: 'Locked by moderator',
    },
    querySelector: () => null,
    addEventListener: (_type, listener) => {
      click = listener
    },
  }
  const classes = new Set(notForKids ? [] : ['d-none'])
  const details = {
    classList: {
      contains: (name) => classes.has(name),
      toggle: (name, force) => (force ? classes.add(name) : classes.delete(name)),
    },
  }
  elements['#js-api-routing'] = { dataset: { baseUrl: '' } }
  elements['top-app-bar__btn-toggle-not-for-kids'] = item
  elements['details-not-for-kids'] = details
  for (const listener of page) listener()
  return { item, details, click }
}

test.beforeEach(() => {
  dialogs = []
  fetches = []
  globalThis.snackbars = []
})

test('marking as not for kids shows the details row', async (t) => {
  const { item, details, click } = setup(0)

  click()

  await t.waitFor(() => assert.equal(globalThis.snackbars.length, 1))
  assert.equal(item.dataset.notForKids, '1')
  assert.equal(details.classList.contains('d-none'), false)
})

test('unmarking as not for kids hides the details row', async (t) => {
  const { item, details, click } = setup(1)

  click()

  await t.waitFor(() => assert.equal(globalThis.snackbars.length, 1))
  assert.equal(item.dataset.notForKids, '0')
  assert.equal(details.classList.contains('d-none'), true)
})

test('moderator-locked project shows error snackbar and keeps details row visible', async () => {
  const { details, click } = setup(2)

  click()
  await sleep(20) // a dialog would open only after an awaited import

  assert.equal(dialogs.length, 0)
  assert.equal(fetches.length, 0)
  assert.deepEqual(globalThis.snackbars, [
    { id: '#share-snackbar', text: 'Locked by moderator', duration: 10000 },
  ])
  assert.equal(details.classList.contains('d-none'), false)
})

test('failed request leaves the details row unchanged', async (t) => {
  t.mock.method(console, 'error', () => {})
  t.mock.method(globalThis.window, 'fetch', async () => {
    return new Response(JSON.stringify({ error: { message: 'Server error' } }), { status: 500 })
  })
  const { item, details, click } = setup(0)

  click()

  await t.waitFor(() => assert.ok(dialogs.some((options) => options.text === 'Server error')))
  assert.equal(item.dataset.notForKids, '0')
  assert.equal(details.classList.contains('d-none'), true)
})
