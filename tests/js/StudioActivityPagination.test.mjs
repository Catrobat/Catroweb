import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '@hotwired/stimulus') {
      return { url: 'data:text/javascript,export class Controller {}', shortCircuit: true }
    }
    if (specifier === '../../Layout/Snackbar') {
      return {
        url: 'data:text/javascript,export const SnackbarDuration = {}; export function showSnackbar() {}',
        shortCircuit: true,
      }
    }
    return next(specifier.startsWith('../../Components/') ? `${specifier}.js` : specifier, context)
  },
})

const { default: ActivityListController } = await import(
  '../../assets/controllers/studio/activity-list_controller.js'
)
hooks.deregister()

function setup(t, fetchPage) {
  const entries = []
  const list = {
    set innerHTML(_html) {
      entries.length = 0
    },
    appendChild(entry) {
      entries.push(entry)
    },
  }

  globalThis.window = { location: { origin: 'https://share.catrobat.org' } }
  globalThis.document = {
    getElementById: () => list,
    createElement: () => ({}),
  }
  t.after(() => {
    delete globalThis.window
    delete globalThis.document
  })
  const fetchMock = t.mock.method(globalThis, 'fetch', fetchPage)
  const controller = new ActivityListController()
  controller.activitiesUrlValue = '/api/studios/1/activities'
  controller.listElementIdValue = 'studioDetailActivityList'
  controller.element = {
    dataset: {
      transError: 'Please try again',
      transLoadMore: 'Mehr laden',
      transTryAgain: 'Erneut versuchen',
    },
  }
  controller.loadMoreTarget = { hidden: true, disabled: false, textContent: 'Mehr laden' }

  return { controller, button: controller.loadMoreTarget, entries, fetchMock }
}

function page(username, cursor = null) {
  return {
    ok: true,
    json: async () => ({
      data: [{ type: 'user', user_id: '1', username }],
      has_more: cursor !== null,
      next_cursor: cursor,
    }),
  }
}

test('load more appends older studio activities once and hides the button on the last page', async (t) => {
  const more = Promise.withResolvers()
  const { controller, button, entries, fetchMock } = setup(t, (url) =>
    url.searchParams.has('cursor') ? more.promise : page('Newest', 'cursor+1'),
  )

  await controller.loadActivities()
  assert.equal(button.hidden, false)

  const loading = controller.loadMoreActivities()
  assert.equal(button.disabled, true)
  await controller.loadMoreActivities()
  assert.equal(fetchMock.mock.callCount(), 2)
  assert.equal(fetchMock.mock.calls[1].arguments[0].searchParams.get('cursor'), 'cursor+1')

  more.resolve(page('Older'))
  await loading

  assert.equal(entries.length, 2)
  assert.match(entries[0].innerHTML, /Newest/)
  assert.match(entries[1].innerHTML, /Older/)
  assert.equal(button.hidden, true)
  assert.equal(button.disabled, false)
})

test('a failed older page can be retried with the same cursor', async (t) => {
  const pages = [page('Newest', 'next'), { ok: false, status: 500 }, page('Older')]
  const { controller, button, entries, fetchMock } = setup(t, () => pages.shift())
  t.mock.method(console, 'error', () => {})

  await controller.loadActivities()
  await controller.loadMoreActivities()
  assert.equal(entries.length, 1)
  assert.equal(button.hidden, false)
  assert.equal(button.disabled, false)
  assert.equal(button.textContent, 'Erneut versuchen')

  await controller.loadMoreActivities()
  assert.equal(fetchMock.mock.calls[2].arguments[0].searchParams.get('cursor'), 'next')
  assert.equal(entries.length, 2)
  assert.equal(button.textContent, 'Mehr laden')
})

test('reopening the activity dialog discards an older response still in flight', async (t) => {
  const pendingPage = Promise.withResolvers()
  const pages = [page('First view', 'next'), pendingPage.promise, page('Reopened')]
  const { controller, button, entries, fetchMock } = setup(t, () => pages.shift())

  await controller.loadActivities()
  const loading = controller.loadMoreActivities()
  await controller.loadActivities()
  pendingPage.resolve(page('Stale', 'another'))
  await loading

  assert.equal(fetchMock.mock.calls[2].arguments[0].searchParams.has('cursor'), false)
  assert.equal(entries.length, 1)
  assert.match(entries[0].innerHTML, /Reopened/)
  assert.equal(button.hidden, true)
  assert.equal(button.disabled, false)
})

test('a failed initial activity load exposes a localized retry with no cursor', async (t) => {
  const retry = Promise.withResolvers()
  const responses = [
    { ok: false, status: 503 },
    retry.promise,
    page('Newest', 'next'),
    page('Older'),
  ]
  const { controller, button, entries, fetchMock } = setup(t, () => responses.shift())
  t.mock.method(console, 'error', () => {})

  await controller.loadActivities()
  assert.equal(entries.length, 0)
  assert.equal(button.hidden, false)
  assert.equal(button.disabled, false)
  assert.equal(button.textContent, 'Erneut versuchen')

  const loading = controller.loadMoreActivities()
  assert.equal(button.disabled, true)
  await controller.loadMoreActivities()
  assert.equal(fetchMock.mock.callCount(), 2)

  retry.reject(new TypeError('Failed to fetch'))
  await loading
  assert.equal(button.hidden, false)
  assert.equal(button.disabled, false)
  assert.equal(button.textContent, 'Erneut versuchen')

  await controller.loadMoreActivities()
  assert.equal(entries.length, 1)
  assert.match(entries[0].innerHTML, /Newest/)
  assert.equal(button.textContent, 'Mehr laden')
  assert.equal(button.hidden, false)
  assert.ok(
    fetchMock.mock.calls
      .slice(0, 3)
      .every(({ arguments: [url] }) => !url.searchParams.has('cursor')),
  )

  await controller.loadMoreActivities()
  assert.equal(fetchMock.mock.calls[3].arguments[0].searchParams.get('cursor'), 'next')
  assert.equal(entries.length, 2)
  assert.equal(button.hidden, true)
})

test('a stale failure does not reveal retry after reopening the activity dialog', async (t) => {
  const stale = Promise.withResolvers()
  const pages = [stale.promise, page('Reopened')]
  const { controller, button, entries } = setup(t, () => pages.shift())
  t.mock.method(console, 'error', () => {})

  const first = controller.loadActivities()
  await controller.loadActivities()
  stale.reject(new TypeError('Failed to fetch'))
  await first

  assert.equal(entries.length, 1)
  assert.equal(button.hidden, true)
  assert.equal(button.textContent, 'Mehr laden')
})
