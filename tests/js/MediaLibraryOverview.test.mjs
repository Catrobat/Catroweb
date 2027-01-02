import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const modules = new Map([
  ['./OverviewPage.css', ''],
  [
    '../Components/HorizontalScroll',
    'export function getHorizontalScrollPosition(element) { const max = element.scrollWidth - element.clientWidth; return { max, left: 0, right: max, end: 0 } } export function scrollTowardsEnd() {}',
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
  }

  // As in a browser, only an element in the visible page has a width
  get isRendered() {
    return this.style.display !== 'none' && Boolean(this.inPage || this.parent?.isRendered)
  }

  get scrollWidth() {
    return this.isRendered ? 1000 : 0
  }

  get clientWidth() {
    return this.isRendered ? 500 : 0
  }

  appendChild(child) {
    child.parent = this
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

async function openOverview(t, responses, scrollHeight = 2000) {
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
  elements['categories-container'].inPage = true
  const window = new FakeElement()
  Object.assign(window, {
    location: { search: '', origin: 'http://localhost' },
    innerHeight: 800,
    scrollY: 0,
  })

  globalThis.window = window
  globalThis.document = {
    documentElement: { scrollHeight },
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
      window.scrollY = scrollHeight - window.innerHeight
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
    json(200, categoryPage('two', { has_more: false })),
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

test('loads the next category page when the first page fits in the viewport', async (t) => {
  const { requests, elements } = await openOverview(
    t,
    [json(200, categoryPage('one')), json(200, categoryPage('two', { has_more: false }))],
    800,
  )

  assert.equal(requests.length, 2)
  assert.equal(new URL(requests[1], 'http://localhost').searchParams.get('cursor'), 'after-one')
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

test('a row is measured in the page, so its arrow shows without another request', async (t) => {
  const asset = { id: 'a', name: 'a', created_at: '2026-01-01T00:00:00Z' }
  const page = (id, hasMore) =>
    json(
      200,
      categoryPage(id, {
        data: [{ id, assets_count: 2, preview_assets: [asset] }],
        has_more: hasMore,
      }),
    )
  const { requests, elements, scrollPage } = await openOverview(t, [
    page('one', true),
    page('two', false),
  ])
  const arrows = () =>
    elements['categories-container'].children.map(
      (section) => section.find((element) => element.textContent === 'chevron_right').style.display,
    )

  assert.deepEqual(arrows(), ['inline-flex'])
  assert.equal(requests.length, 1)

  await scrollPage()
  assert.deepEqual(arrows(), ['inline-flex', 'inline-flex'])
  assert.equal(requests.length, 2)
})

for (const fails of [false, true]) {
  test(`a short asset row continues loading after releasing the lock, without retrying errors (${fails})`, async (t) => {
    const width = Object.getOwnPropertyDescriptor(FakeElement.prototype, 'scrollWidth')
    Object.defineProperty(FakeElement.prototype, 'scrollWidth', {
      configurable: true,
      get() {
        return this.dataset.categoryId ? this.children.length * 100 : width.get.call(this)
      },
    })
    t.after(() => Object.defineProperty(FakeElement.prototype, 'scrollWidth', width))
    const asset = (id) => ({ id, name: id, created_at: '2026-01-01T00:00:00Z' })
    const { requests } = await openOverview(t, [
      json(200, {
        data: [{ id: 'one', assets_count: 3, preview_assets: [asset('a')] }],
        has_more: false,
      }),
      json(200, { data: [asset('b')], has_more: true, next_cursor: 'after-b' }),
      fails ? json(500, {}) : json(200, { data: [asset('c')], has_more: false, next_cursor: null }),
    ])
    await settle()
    await settle()
    assert.equal(requests.length, 3)
    assert.equal(new URL(requests[2], 'http://localhost').searchParams.get('cursor'), 'after-b')
    await settle()
    assert.equal(requests.length, 3)
  })
}
