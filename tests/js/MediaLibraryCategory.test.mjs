import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const stubs = new Map([
  ['../Api/ResponseHelper', 'export const normalizeApiResponse = (data) => data'],
  ['../Layout/ImageVariants', 'export function createPictureElement() {}'],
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
