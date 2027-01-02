import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const mocks = new Map([
  [
    '../Api/ApiHelper',
    `export class ApiFetch {
      constructor(url) { this.url = url }
      async run() {
        globalThis.notificationRequests.push(this.url)
        const page = globalThis.notificationPages.shift()
        if (page instanceof Error) throw page
        return page
      }
    }`,
  ],
  ['../Layout/BadgeCache', 'export function clearSidebarBadge() {}'],
  ['../Layout/ImageVariants', 'export function buildPictureHTML() { return "<img>" }'],
  [
    '../Layout/Snackbar',
    'export const SnackbarDuration = {}; export function showSnackbar(...args) { globalThis.notificationSnackbars.push(args) }',
  ],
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
let html = ''
const element = {
  dataset: {
    baseUrl: '',
    profilePath: '/app/user',
    unknownUser: 'Unknown user',
    notificationsClearError: 'Could not clear notifications',
    somethingWentWrongError: 'Something went wrong',
  },
  addEventListener() {},
  querySelectorAll: () => [],
  querySelector: (selector) =>
    selector === '.notification-item' && html.includes('class="notification-item"')
      ? element
      : null,
  insertAdjacentHTML: (_position, content) => {
    html += content
  },
}
globalThis.document = {
  baseURI: 'http://localhost/app/notifications',
  createElement: () => ({ content: { querySelectorAll: () => [] } }),
  addEventListener: (_event, callback) => {
    start = callback
  },
  querySelector: () => element,
  getElementById: (id) => (id.startsWith('no-notif') ? null : element),
}
globalThis.window = { addEventListener() {} }
globalThis.notificationSnackbars = []
globalThis.notificationRequests = []

await import('../../assets/User/NotificationsPage.js')
hooks.deregister()

async function render(t, notification) {
  t.mock.method(globalThis, 'setTimeout', () => 0)
  html = ''
  globalThis.notificationPages = [{ data: [{ id: '1', message: '', ...notification }] }]
  start()
  await new Promise(setImmediate)
  return html
}

async function loadPages(t, pages) {
  html = ''
  globalThis.notificationPages = pages
  const classes = new Set(['d-none'])
  const classList = {
    toggle: (name, enabled) => (enabled ? classes.add(name) : classes.delete(name)),
  }
  const empty = { parentElement: { classList } }
  t.mock.method(document, 'getElementById', (id) => (id === 'no-notif-all' ? empty : element))
  const scroll = mockScroll(t)
  t.mock.method(globalThis, 'setTimeout', () => 0)
  start()
  await new Promise(setImmediate)
  if (pages.length) {
    scroll()
    await new Promise(setImmediate)
  }
  assert.equal(pages.length, 0)
  return classes
}

function mockScroll(t) {
  let scroll
  t.mock.method(window, 'addEventListener', (_event, callback) => {
    scroll = callback
  })
  window.scrollY = 800
  window.innerHeight = 1000
  document.documentElement = { scrollHeight: 2000 }
  globalThis.requestAnimationFrame = (callback) => callback()
  t.after(() => delete globalThis.requestAnimationFrame)
  return () => scroll()
}

function mockShowMore(t) {
  const button = {
    hidden: true,
    addEventListener: (_event, callback) => {
      button.click = callback
    },
  }
  t.mock.method(document, 'getElementById', (id) =>
    id === 'notifications-show-more' ? button : id.startsWith('no-notif') ? null : element,
  )
  return button
}

test('an empty final page keeps the empty message hidden when earlier cards exist', async (t) => {
  const classes = await loadPages(t, [
    {
      data: [{ id: '1', type: 'studio', message: 'Studio warning' }],
      has_more: true,
      next_cursor: 'next',
    },
    { data: [], has_more: false, next_cursor: null },
  ])
  assert.match(html, /Studio warning/)
  assert.ok(classes.has('d-none'))
  assert.ok(!classes.has('d-block'))
})

test('a tab with no notifications shows the empty message', async (t) => {
  const classes = await loadPages(t, [{ data: [], has_more: false, next_cursor: null }])
  assert.ok(classes.has('d-block'))
  assert.ok(!classes.has('d-none'))
})

test('a notification without a sender shows an icon and no profile link', async (t) => {
  const page = await render(t, { type: 'studio', studio: 'studio-1', message: 'Studio warning' })
  assert.match(page, /notification-broadcast-icon/)
  assert.match(page, /Studio warning/)
  assert.doesNotMatch(page, /\/app\/user/)
})

test('a sender whose account is gone is named without a link', async (t) => {
  const page = await render(t, { type: 'studio', message: '%user_link% commented in studio A.' })
  assert.match(page, />Unknown user commented in studio A\.</)
  assert.doesNotMatch(page, /\/app\/user/)
})

test('a notification with a sender links to their profile', async (t) => {
  const page = await render(t, {
    type: 'studio',
    from: 'user-1',
    from_name: 'Ada',
    message: '%user_link% commented in studio A.',
  })
  assert.match(page, /<a href="\/app\/user\/user-1">\s*<img>/)
  assert.match(page, /<a href="\/app\/user\/user-1">Ada<\/a> commented in studio A\./)
})

test('scrolling pauses after a failed load and resumes after Show more succeeds', async (t) => {
  t.mock.method(globalThis, 'setTimeout', () => 0)
  const scroll = mockScroll(t)
  html = ''
  globalThis.notificationSnackbars.length = 0
  globalThis.notificationRequests.length = 0
  const showMore = mockShowMore(t)
  globalThis.notificationPages = [
    { data: [], has_more: true, next_cursor: 'next' },
    new Error('Network unavailable'),
    {
      data: [{ id: '1', type: 'studio', message: 'Recovered' }],
      has_more: true,
      next_cursor: 'last',
    },
    { data: [], has_more: false },
  ]

  start()
  assert.equal(showMore.hidden, true)
  assert.equal(showMore.disabled, true)
  await new Promise(setImmediate)
  assert.equal(showMore.hidden, false)
  assert.equal(showMore.disabled, false)

  scroll()
  await new Promise(setImmediate)
  scroll()
  await new Promise(setImmediate)
  scroll()
  await new Promise(setImmediate)
  assert.equal(globalThis.notificationPages.length, 2)
  assert.equal(globalThis.notificationSnackbars.length, 1)

  showMore.click()
  await new Promise(setImmediate)
  assert.match(html, /Recovered/)
  assert.equal(showMore.hidden, false)

  scroll()
  await new Promise(setImmediate)
  assert.equal(globalThis.notificationPages.length, 0)
  assert.equal(showMore.hidden, true)
  assert.deepEqual(
    globalThis.notificationRequests.map((url) =>
      new URL(url, 'https://example.test').searchParams.get('cursor'),
    ),
    [null, 'next', 'next', 'last'],
  )
})

test('a first-page 404 shows only the clear error and reveals the retry button', async (t) => {
  t.mock.method(globalThis, 'setTimeout', () => 0)
  const showMore = mockShowMore(t)
  globalThis.notificationSnackbars.length = 0
  globalThis.notificationPages = [new Error('ERROR 404: {"message":"Not found"}')]

  start()
  assert.equal(showMore.hidden, true)
  await new Promise(setImmediate)

  assert.equal(showMore.hidden, false)
  assert.equal(showMore.disabled, false)
  assert.deepEqual(
    globalThis.notificationSnackbars.map(([, message]) => message),
    [element.dataset.notificationsClearError],
  )
})

test('a failed background mark-as-read request stays silent when the feed loads', async (t) => {
  let markAsRead
  t.mock.method(globalThis, 'setTimeout', (callback) => {
    markAsRead = callback
  })
  html = ''
  globalThis.notificationSnackbars.length = 0
  globalThis.notificationPages = [
    { data: [{ id: '1', type: 'studio', message: 'Studio warning' }], has_more: false },
    new Error('Network unavailable'),
  ]

  start()
  await new Promise(setImmediate)
  markAsRead()
  await new Promise(setImmediate)

  assert.match(html, /Studio warning/)
  assert.equal(globalThis.notificationPages.length, 0)
  assert.equal(globalThis.notificationSnackbars.length, 0)
})

test('links inside notifications do not also navigate the current tab through the row', async (t) => {
  let clickRow
  const tabContent = {
    addEventListener: (_type, handler) => {
      clickRow = handler
    },
  }
  t.mock.method(document, 'querySelector', (selector) =>
    selector === '.tab-content' ? tabContent : element,
  )
  const assign = t.mock.fn()
  const previousLocation = window.location
  window.location = { origin: 'http://localhost', assign }
  t.after(() => {
    window.location = previousLocation
  })
  await render(t, { type: 'comment', project: '123', message: 'A comment' })
  const row = {
    getAttribute: (name) => (name === 'data-notification-instance' ? 'comment' : '123'),
  }
  for (const modifiers of [{}, { ctrlKey: true }, { metaKey: true }, { shiftKey: true }]) {
    const preventDefault = t.mock.fn()
    clickRow({
      ...modifiers,
      preventDefault,
      target: {
        closest: (selector) =>
          selector === 'a[href]'
            ? { href: '/app/user/sender' }
            : selector === '.notification-item'
              ? row
              : null,
      },
    })
    assert.equal(assign.mock.callCount(), 0)
    assert.equal(preventDefault.mock.callCount(), 0)
  }
  clickRow({ target: { closest: (selector) => (selector === 'a[href]' ? null : row) } })
  assert.equal(assign.mock.callCount(), 1)
  assert.equal(assign.mock.calls[0].arguments[0], 'project/123')
})

test('page links from the API open in the current flavor', async (t) => {
  const previous = { ...element.dataset }
  const previousLocation = window.location
  Object.assign(element.dataset, { baseUrl: '/index.php', theme: 'luna' })
  window.location = { origin: 'http://localhost' }
  t.after(() => {
    element.dataset = previous
    window.location = previousLocation
  })

  for (const [url, expected] of [
    ['/index.php/app/studio/1', '/index.php/luna/studio/1'],
    ['/index.php/app/docs/start#comments', '/index.php/luna/docs/start#comments'],
    ['/index.php/admin/moderation/list', '/index.php/admin/moderation/list'],
  ]) {
    const row = await render(t, { type: 'moderation', url, message: 'A notice' })

    assert.ok(row.includes(`data-notification-redirect="${expected}"`), row)
    assert.ok(row.includes(`href="http://localhost${expected}"`), row)
  }
})

test('clicking the active filter keeps it selected', async (t) => {
  const clicks = {}
  t.mock.method(document, 'getElementById', (id) =>
    id.startsWith('no-notif')
      ? null
      : { ...element, addEventListener: (_event, callback) => (clicks[id] = callback) },
  )
  await render(t, { type: 'follow' })
  const event = { preventDefault: t.mock.fn() }

  clicks['all-notif'](event)

  assert.equal(event.preventDefault.mock.callCount(), 1)
})
