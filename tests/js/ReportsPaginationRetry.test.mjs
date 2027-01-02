import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const mocks = new Map([
  [
    '../Api/ApiHelper',
    'export class ApiFetch { constructor(url) { this.url = url } run() { return window.requestReports(this.url) } }',
  ],
  ['../Components/PageLocale', 'export function getPageLocales() { return "en" }'],
  [
    '../Layout/Snackbar',
    'export function showSnackbar(...args) { window.reportErrors.push(args) }',
  ],
  ['../Moderation/ReportCategories', 'export function reportDialogTexts() { return {} }'],
])

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (mocks.has(specifier) || specifier.startsWith('@material/') || specifier.endsWith('.css')) {
      return {
        url: `data:text/javascript,${encodeURIComponent(mocks.get(specifier) ?? '')}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    return next(specifier === '../Components/HtmlEscape' ? `${specifier}.js` : specifier, context)
  },
})

let start
globalThis.document = {
  addEventListener(event, callback) {
    assert.equal(event, 'DOMContentLoaded')
    start = callback
  },
}
await import('../../assets/User/ReportsPage.js')
delete globalThis.document
hooks.deregister()

function createReportsPage(t, pages) {
  const requests = []
  const reportErrors = []
  const pane = {
    querySelectorAll: () => [],
    querySelector: () => ({ classList: { remove() {} } }),
  }
  let scroll
  const showMore = {
    hidden: true,
    addEventListener: (_event, callback) => {
      showMore.click = callback
    },
  }
  globalThis.document = {
    documentElement: { scrollHeight: 2000 },
    querySelector: () => ({ dataset: { baseUrl: '', errorMessage: 'Reports failed to load' } }),
    getElementById: (id) =>
      id === 'reports-show-more'
        ? showMore
        : id === 'js-api-routing'
          ? { dataset: { index: '/luna/' } }
          : id.startsWith('reports-')
            ? pane
            : { addEventListener() {} },
  }
  globalThis.window = {
    scrollY: 800,
    innerHeight: 1000,
    addEventListener: (_event, callback) => {
      scroll = callback
    },
    async requestReports(url) {
      requests.push(new URL(url, 'https://example.test').searchParams.get('cursor'))
      const page = pages.shift()
      if (page instanceof Error) throw page
      return page
    },
    reportErrors,
  }
  globalThis.requestAnimationFrame = (callback) => callback()
  t.after(() => {
    delete globalThis.document
    delete globalThis.window
    delete globalThis.requestAnimationFrame
  })
  start()
  return { requests, reportErrors, showMore, scroll: () => scroll() }
}

const settle = () => new Promise(setImmediate)

test('failed report pages only retry on Show more and preserve their cursor', async (t) => {
  const { requests, reportErrors, showMore, scroll } = createReportsPage(t, [
    { data: [], has_more: true, next_cursor: 'page-2' },
    new Error('Network unavailable'),
    new Error('Network still unavailable'),
    { data: [], has_more: true, next_cursor: 'page-3' },
    { data: [], has_more: false, next_cursor: null },
  ])

  await settle()
  scroll()
  await settle()
  assert.deepEqual(requests, [null, 'page-2'])
  assert.equal(reportErrors.length, 1)
  assert.equal(showMore.hidden, false)
  assert.equal(showMore.disabled, false)

  scroll()
  await settle()
  assert.deepEqual(requests, [null, 'page-2'])
  assert.equal(reportErrors.length, 1)

  showMore.click()
  await settle()
  assert.equal(reportErrors.length, 2)
  scroll()
  await settle()
  assert.deepEqual(requests, [null, 'page-2', 'page-2'])

  showMore.click()
  await settle()
  scroll()
  await settle()
  assert.deepEqual(requests, [null, 'page-2', 'page-2', 'page-2', 'page-3'])
  assert.equal(showMore.hidden, true)
})

test('Show more can recover from a failed initial reports request', async (t) => {
  const { requests, reportErrors, showMore, scroll } = createReportsPage(t, [
    new Error('Network unavailable'),
    { data: [], has_more: false, next_cursor: null },
  ])

  await settle()
  scroll()
  await settle()
  assert.deepEqual(requests, [null])
  assert.equal(reportErrors.length, 1)
  assert.equal(showMore.hidden, false)

  showMore.click()
  await settle()
  assert.deepEqual(requests, [null, null])
  assert.equal(showMore.hidden, true)
})

test('an ended session opens the themed login page', async (t) => {
  createReportsPage(t, [new Error('ERROR 401: {"code":401}')])
  window.location = {}

  await settle()
  assert.equal(window.location.href, '/luna/login')
})

test('clicking the active filter keeps it selected', async (t) => {
  const page = { data: [], has_more: false }
  createReportsPage(t, [page, page])
  const clicks = {}
  const getElement = document.getElementById
  t.mock.method(document, 'getElementById', (id) =>
    id === 'all-reports'
      ? { addEventListener: (_event, callback) => (clicks[id] = callback) }
      : getElement(id),
  )
  start()
  await settle()
  const event = { preventDefault: t.mock.fn() }

  clicks['all-reports'](event)

  assert.equal(event.preventDefault.mock.callCount(), 1)
})
