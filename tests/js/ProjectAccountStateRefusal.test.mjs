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
  ['@hotwired/stimulus', 'export class Controller {}'],
])

// Resolve extensionless imports as Vite does, without styles and web components. Dialogs are recorded.
registerHooks({
  resolve(specifier, context, next) {
    if (stubs.has(specifier)) return module(stubs.get(specifier))
    if (specifier.endsWith('.css') || specifier.startsWith('@material/')) return module('')
    if (specifier.endsWith('/RetentionTooltip')) return module('')
    if (specifier.endsWith('/TopBar')) {
      return module(
        'export function showCustomTopBarTitle() {}; export function showDefaultTopBarTitle() {}',
      )
    }
    const path = /^\.\.?\//.test(specifier) && !/\.m?js$/.test(specifier) ? '.js' : ''
    const resolved = next(specifier + path, context)
    return resolved.url.includes('/assets/') ? { ...resolved, format: 'module' } : resolved
  },
})

const refusal = (message) => new Response(JSON.stringify({ error: { message } }), { status: 403 })

let dialogs
const elements = {}
const page = []
globalThis.onDialog = (options) => {
  dialogs.push(options)
  return { isConfirmed: true, value: true }
}
globalThis.globalConfiguration = {
  messages: { accountNotVerifiedText: 'Verify', accountSuspendedText: 'Suspended' },
}
globalThis.window = { fetch: async () => refusal('Your account has been suspended.') }
globalThis.fetch = (...args) => globalThis.window.fetch(...args)
globalThis.document = {
  addEventListener: (type, listener) => {
    if (type === 'DOMContentLoaded') page.push(listener)
  },
  getElementById: (id) => elements[id] ?? null,
  querySelector: (selector) => elements[selector] ?? null,
}
globalThis.CSS = { escape: (value) => value }
console.error = () => {}

test.beforeEach(() => {
  dialogs = []
  elements['#js-api-routing'] = { dataset: { baseUrl: '' } }
})

// The refusal is the only dialog with a text; confirm dialogs have a title.
async function refusalText() {
  for (let i = 0; i < 100; i++) {
    const dialog = dialogs.find((options) => options.text)
    if (dialog) return dialog.text
    await sleep(5)
  }
}

// A project card with a single button in its options menu.
function card(action) {
  let click
  const button = {
    dataset: { projectId: '1' },
    closest: () => ({ style: {} }),
    addEventListener: (_type, listener) => {
      click = listener
    },
  }
  return {
    dataset: {},
    querySelector: () => null,
    querySelectorAll: (selector) => (selector === `[data-action="${action}"]` ? [button] : []),
    click: () => click({ preventDefault() {}, stopPropagation() {} }),
  }
}

test('a refused settings change names the account state', async () => {
  const { default: ProjectApi } = await import('../../assets/Api/ProjectApi.js')
  let saved = false

  new ProjectApi().updateProject('1', { private: true }, () => {
    saved = true
  })

  assert.equal(await refusalText(), 'Suspended')
  assert.equal(saved, false)
})

test('a refused custom URL names the account state', async (t) => {
  const { submitCustomSlug } = await import('../../assets/Project/Project.js')
  t.mock.method(globalThis.window, 'fetch', async () => refusal('Email verification required.'))
  const messages = []

  const result = await submitCustomSlug('', '1', 'slug', 'Save failed', {
    showValidationMessage: (text) => messages.push(text),
  })

  assert.equal(result, false)
  assert.deepEqual(messages, ['Verify'])
})

test('a refused deletion on the project page names the account state', async () => {
  let click
  await import('../../assets/Project/Project.js')
  elements['top-app-bar__btn-delete-project'] = {
    dataset: { projectId: '1' },
    addEventListener: (_type, listener) => {
      click = listener
    },
  }
  for (const listener of page) listener()

  await click()

  assert.equal(await refusalText(), 'Suspended')
})

test('a refused deletion on a profile names the account state and keeps the card', async () => {
  const { ProjectList } = await import('../../assets/Project/ProjectList.js')
  const wrapper = card('delete')
  wrapper.remove = () => assert.fail('The project was not deleted')
  ProjectList.prototype._bindActionsForElement.call({ container: { dataset: {} } }, wrapper)

  await wrapper.click()

  assert.equal(await refusalText(), 'Suspended')
})

test('a refused deletion on the browse page names the account state', async () => {
  const { default: BrowseController } = await import(
    '../../assets/controllers/project/browse_controller.js'
  )
  const container = card('delete')
  const controller = new BrowseController()
  controller.element = { dataset: {} }
  controller.apiBaseUrlValue = '/api'
  controller._bindCardEvents(container)

  await container.click()

  assert.equal(await refusalText(), 'Suspended')
})
