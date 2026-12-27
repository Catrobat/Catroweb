import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const modules = new Map([
  ['./OverviewPage.css', ''],
  [
    '../Components/HorizontalScroll',
    'export function getHorizontalScrollPosition() { return { max: 0, left: 0, right: 0, end: 0 } } export function scrollTowardsEnd() {}',
  ],
  ['../Layout/ImageVariants', 'export function createPictureElement() { return {} }'],
  [
    '../Layout/TopBar',
    'export function showTopBarDefault() {} export function showTopBarDownload() {}',
  ],
  ['./FileTypeFilter', 'export function getFileTypeFilter() { return null }'],
])

registerHooks({
  resolve(specifier, context, next) {
    if (modules.has(specifier)) {
      return {
        url: `data:text/javascript,${encodeURIComponent(modules.get(specifier))}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    return next(specifier, context)
  },
})

class FakeElement {
  constructor() {
    this.children = []
    this.listeners = {}
    this.style = {}
    this.dataset = {}
    this.classList = { add() {}, toggle() {} }
    this.scrollWidth = 1000
    this.clientWidth = 500
  }

  appendChild(child) {
    this.children.push(child)
    return child
  }

  addEventListener(type, listener) {
    this.listeners[type] = listener
  }

  setAttribute() {}

  closest() {
    return null
  }

  find(predicate) {
    if (predicate(this)) return this
    for (const child of this.children) {
      const match = child.find?.(predicate)
      if (match) return match
    }
    return null
  }
}

const json = (status, body) => ({
  ok: status < 400,
  status,
  json: async () => body,
})

const settle = () => new Promise((resolve) => setImmediate(resolve))

let pageNumber = 0

async function openOverview(t, responses) {
  const container = new FakeElement()
  container.dataset = {
    pathMediaLibraryApi: '/api/media/library',
    pathMediaAssetsApi: '/api/media/assets',
    pathMediaCategoryWeb: '/media-library/CATEGORY-ID',
    translations: '{}',
  }
  const elements = {
    'loading-spinner': new FakeElement(),
    'categories-container': new FakeElement(),
    'pagination-container': new FakeElement(),
    'no-categories': new FakeElement(),
    'load-error': new FakeElement(),
    'load-error-retry': new FakeElement(),
  }
  const window = new FakeElement()
  Object.assign(window, {
    location: { search: '', origin: 'http://localhost' },
    innerHeight: 800,
    scrollY: 0,
  })

  globalThis.window = window
  globalThis.document = {
    documentElement: { scrollHeight: 800 },
    querySelector: () => container,
    getElementById: (id) => elements[id] ?? null,
    createElement: () => new FakeElement(),
  }

  const requests = []
  t.mock.method(globalThis, 'fetch', async (url) => {
    requests.push(String(url))
    return responses.shift()
  })
  t.mock.method(console, 'error', () => {})

  await import(`../../assets/MediaLibrary/OverviewPage.js?page=${++pageNumber}`)
  await settle()

  return {
    requests,
    elements,
    scrollPage: async () => {
      window.listeners.scroll()
      await settle()
    },
    tryAgain: async () => {
      elements['load-error-retry'].listeners.click()
      await settle()
    },
  }
}

const categoryPage = (id, extra = {}) => ({
  data: [{ id, name: id, assets_count: 0, preview_assets: [] }],
  next_cursor: `after-${id}`,
  has_more: true,
  ...extra,
})

test('a rate limited first load shows an error instead of "no categories"', async (t) => {
  const { requests, elements, tryAgain } = await openOverview(t, [
    json(429, {}),
    json(200, categoryPage('one')),
  ])

  assert.equal(elements['load-error'].style.display, 'block')
  assert.notEqual(elements['no-categories'].style.display, 'block')

  await tryAgain()
  assert.equal(requests.length, 2)
  assert.equal(elements['load-error'].style.display, 'none')
  assert.equal(elements['categories-container'].style.display, 'block')
  assert.equal(elements['categories-container'].children.length, 1)
})

test('a failed next page stops automatic loading until "try again"', async (t) => {
  const { requests, elements, scrollPage, tryAgain } = await openOverview(t, [
    json(200, categoryPage('one')),
    json(500, { message: 'An unsuspected error occurred.' }),
    json(200, categoryPage('two')),
  ])

  await scrollPage()
  assert.equal(elements['load-error'].style.display, 'block')
  assert.notEqual(elements['no-categories'].style.display, 'block')

  await scrollPage()
  await scrollPage()
  assert.equal(requests.length, 2)

  await tryAgain()
  assert.equal(requests.length, 3)
  assert.equal(requests[2], requests[1])
  assert.equal(elements['load-error'].style.display, 'none')
  assert.equal(elements['categories-container'].children.length, 2)
})

test('an empty library still shows "no categories"', async (t) => {
  const { elements } = await openOverview(t, [json(200, { data: [], has_more: false })])

  assert.equal(elements['no-categories'].style.display, 'block')
  assert.notEqual(elements['load-error'].style.display, 'block')
})

test('a failed row request keeps the row pagination', async (t) => {
  const asset = { id: 'a', name: 'a', created_at: '2026-01-01T00:00:00Z' }
  const { requests, elements } = await openOverview(t, [
    json(200, {
      data: [{ id: 'one', name: 'one', assets_count: 2, preview_assets: [asset] }],
      has_more: false,
    }),
    json(500, { message: 'An unsuspected error occurred.' }),
    json(200, { data: [], has_more: false }),
  ])
  const row = elements['categories-container'].find((element) => element.dataset.categoryId)

  row.listeners.scroll()
  await settle()
  row.listeners.scroll()
  await settle()

  assert.equal(requests.length, 3)
  assert.equal(requests[2], requests[1])
})
