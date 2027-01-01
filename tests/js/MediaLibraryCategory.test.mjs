import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const stubs = new Map([
  ['../Api/ResponseHelper', 'export const normalizeApiResponse = (data) => data'],
  [
    '../Layout/ImageVariants',
    "export function createPictureElement() { return { tagName: 'IMG', addEventListener() {} } }",
  ],
  [
    '../Layout/Snackbar',
    'export const SnackbarDuration = {}; export function replaceSnackbar() {}',
  ],
  [
    '../Layout/TopBar',
    'export function showTopBarDefault() {} export function showTopBarDownload() {}',
  ],
  ['./FileTypeFilter', 'export function getFileTypeFilter() { return null }'],
])

registerHooks({
  resolve(specifier, context, next) {
    const stub = stubs.get(specifier)
    if (stub === undefined) return next(specifier, context)
    return {
      url: `data:text/javascript,${encodeURIComponent(stub)}`,
      format: 'module',
      shortCircuit: true,
    }
  },
})

const settle = () => new Promise((resolve) => setImmediate(resolve))

test('a failed request shows an error and "try again" reloads', async (t) => {
  const element = () => ({
    style: {},
    listeners: {},
    addEventListener(type, listener) {
      this.listeners[type] = listener
    },
    remove() {},
  })
  const elements = { 'load-error': element(), 'load-error-retry': element() }
  const window = Object.assign(element(), { innerHeight: 800, scrollY: 0 })
  globalThis.window = window
  globalThis.document = {
    documentElement: { scrollHeight: 800 },
    getElementById: (id) => elements[id] ?? null,
    querySelector: () => null,
  }

  const responses = [
    { ok: false, status: 500 },
    { ok: true, json: async () => ({ data: [], has_more: false }) },
  ]
  const fetchMock = t.mock.method(globalThis, 'fetch', async () => responses.shift())
  t.mock.method(console, 'error', () => {})

  const { MediaLib } = await import('../../assets/MediaLibrary/MediaLib.js')
  MediaLib('id', 'Figures', '', 'pocketcode', {}, '/api/media/assets?category_id=id', '')
  await settle()
  assert.equal(elements['load-error'].style.display, 'block')

  window.listeners.scroll()
  assert.equal(fetchMock.mock.callCount(), 1)

  elements['load-error-retry'].listeners.click()
  await settle()
  assert.equal(fetchMock.mock.callCount(), 2)
  assert.equal(elements['load-error'].style.display, 'none')
})

test('an image asset renders its name and supports selection and deselection', async (t) => {
  function element(tagName = 'div') {
    const classes = new Set()
    return {
      tagName,
      style: {},
      children: [],
      listeners: {},
      attributes: {},
      classList: {
        add: (...names) =>
          names.forEach((name) => {
            classes.add(name)
          }),
        toggle: (name, enabled) => (enabled ? classes.add(name) : classes.delete(name)),
        contains: (name) => classes.has(name),
      },
      appendChild(child) {
        this.children.push(child)
      },
      setAttribute(name, value) {
        this.attributes[name] = value
      },
      addEventListener(type, handler) {
        this.listeners[type] = handler
      },
      querySelector() {
        return this.children.find((child) => child.tagName === 'button')
      },
    }
  }
  const files = element()
  const count = element()
  const previousDocument = globalThis.document
  const previousWindow = globalThis.window
  t.after(() => {
    globalThis.document = previousDocument
    globalThis.window = previousWindow
  })
  globalThis.window = { innerHeight: 800, scrollY: 0, addEventListener() {} }
  globalThis.document = {
    documentElement: { scrollHeight: 1600 },
    createElement: element,
    getElementById: (id) => (id === 'top-app-bar__download-nr-selected' ? count : null),
    querySelector: (selector) => (selector === '#content .category .files' ? files : null),
  }
  t.mock.method(globalThis, 'fetch', async () => ({
    ok: true,
    json: async () => ({
      data: [{ id: 'asset', name: 'Example', file_type: 'IMAGE' }],
      has_more: false,
    }),
  }))
  const { MediaLib } = await import('../../assets/MediaLibrary/MediaLib.js')
  MediaLib(
    'id',
    'Images',
    '',
    'pocketcode',
    {
      type: { unknown: 'Image' },
      elementsSingular: 'element',
      elementsPlural: 'elements',
    },
    '/api/media/assets?category_id=id',
    '',
  )
  await settle()
  assert.equal(files.children.length, 1)
  const card = files.children[0]
  const name = card.children.at(-1).children[0]
  assert.equal(name.tagName, 'div')
  assert.equal(name.textContent, 'Example')
  const select = card.children[0]
  for (const selected of [true, false]) {
    card.listeners.click({ target: select })
    assert.equal(card.classList.contains('selected'), selected)
    assert.equal(select.attributes['aria-pressed'], String(selected))
    assert.equal(count.innerText, selected ? '1 element' : '0 elements')
  }
})
