import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test, { after } from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === 'sweetalert2') {
      return {
        url: 'data:text/javascript,export default { fire() { return globalThis.confirmAchievement() } }',
        format: 'module',
        shortCircuit: true,
      }
    }
    if (
      specifier.endsWith('.css') ||
      specifier === 'external-svg-loader' ||
      specifier === '../Components/TabBar'
    ) {
      return { url: 'data:text/javascript,', format: 'module', shortCircuit: true }
    }
    const path =
      /^(\.\.\/Api\/|\.\.\/Components\/|\.\.\/Layout\/|\.\/AchievementBadge|\.\/BadgeCache)/.test(
        specifier,
      ) && !specifier.endsWith('.js')
        ? `${specifier}.js`
        : specifier
    return { ...next(path, context), format: 'module' }
  },
})
after(() => hooks.deregister())

const achievementID = 'sidebar_badge--unseen-achievements'
const notificationID = 'sidebar_badge--unseen-notifications'
let pageNumber = 0

function setup(t) {
  const storage = new Map()
  globalThis.localStorage = {
    getItem: (key) => storage.get(key) ?? null,
    setItem: (key, value) => storage.set(key, value),
    removeItem: (key) => storage.delete(key),
  }
  t.mock.method(globalThis, 'setTimeout', () => 0)
  t.after(() => {
    delete globalThis.localStorage
    delete globalThis.document
    delete globalThis.window
    delete globalThis.confirmAchievement
  })
  return storage
}

const settle = () => new Promise(setImmediate)

async function loadPage(t, userId, fetch, achievements = false) {
  userId = `${t.name}:${userId}`
  const listeners = []
  const achievementBadge = { innerHTML: '', style: { display: 'none' } }
  const notificationBadge = { innerHTML: '', style: { display: 'none' } }
  const elements = {
    sidebar: { offsetWidth: 240 },
    'sidebar-overlay': { addEventListener() {} },
    [achievementID]: achievementBadge,
    [notificationID]: notificationBadge,
  }
  globalThis.document = {
    documentElement: { dir: 'ltr' },
    getElementById: (id) => elements[id],
    querySelector: (selector) => {
      if (selector === '.js-user-state') return { dataset: { isUserLoggedIn: 'true', userId } }
      if (selector === '.js-sidebar') return { dataset: { baseUrl: '' } }
      if (selector === '.js-achievements' && achievements)
        return {
          dataset: {
            baseUrl: '',
            popupBackgroundSvg: '',
            transPopupTitle: 'New',
            transPopupSubtitle: 'Award',
            transPopupConfirm: 'OK',
          },
        }
      return null
    },
    createElement: () => ({
      textContent: '',
      get innerHTML() {
        return this.textContent
      },
    }),
    querySelectorAll: () => [],
    addEventListener: (event, callback) => {
      if (event === 'DOMContentLoaded') listeners.push(callback)
    },
  }
  globalThis.window = { innerWidth: 1024, fetch: t.mock.fn(fetch) }
  const request = globalThis.window.fetch
  await import(`../../assets/Layout/Sidebar.js?page=${++pageNumber}`)
  if (achievements) await import(`../../assets/User/AchievementsPage.js?page=${pageNumber}`)
  for (const listener of listeners) listener()
  await settle()
  return { achievementBadge, notificationBadge, request }
}

const mostRecent = {
  title: 'Achievement',
  badge_svg_path: '',
  banner_color: '',
  banner_svg_path: '',
}

function mockFetch(count, readResponse, notificationCount = 0) {
  return async (url) => {
    if (url.endsWith('/notifications/count')) return Response.json({ total: notificationCount })
    if (url.endsWith('/achievements/count')) return Response.json({ count })
    if (url.endsWith('/achievements/read')) return readResponse.promise
    return Response.json({ show_animation: true, most_recent: mostRecent })
  }
}

test('confirmed achievements stay hidden on the next page', async (t) => {
  setup(t)
  const read = Promise.withResolvers()
  const confirm = Promise.withResolvers()
  const popup = Promise.withResolvers()
  globalThis.confirmAchievement = () => {
    popup.resolve()
    return confirm.promise
  }
  const page = await loadPage(t, 'account-a', mockFetch(2, read), true)
  await popup.promise
  assert.equal(page.achievementBadge.innerHTML, '2')
  confirm.resolve({ value: true })
  await settle()
  read.resolve(new Response(null, { status: 204 }))
  await settle()
  assert.equal(page.achievementBadge.style.display, 'none')

  const next = await loadPage(t, 'account-a', mockFetch(0, read))
  assert.equal(next.achievementBadge.style.display, 'none')
  assert.equal(next.request.mock.callCount(), 0)
})

test('a different account does not see the previous account’s badge counts', async (t) => {
  setup(t)
  const read = Promise.withResolvers()
  const first = await loadPage(t, 'account-a', mockFetch(2, read, 7))
  assert.equal(first.achievementBadge.innerHTML, '2')
  assert.equal(first.notificationBadge.innerHTML, '7')
  const second = await loadPage(t, 'account-b', mockFetch(0, read, 0))
  assert.equal(second.achievementBadge.style.display, 'none')
  assert.equal(second.notificationBadge.style.display, 'none')
  assert.equal(second.request.mock.callCount(), 2)
})

test('a failed mark-as-read keeps the achievement badge visible', async (t) => {
  setup(t)
  const read = Promise.withResolvers()
  const confirm = Promise.withResolvers()
  const popup = Promise.withResolvers()
  globalThis.confirmAchievement = () => {
    popup.resolve()
    return confirm.promise
  }
  const page = await loadPage(t, 'account-a', mockFetch(2, read), true)
  await popup.promise
  const log = t.mock.method(console, 'error', () => {})
  confirm.resolve({ value: true })
  await settle()
  read.resolve(new Response(null, { status: 500 }))
  await settle()
  assert.equal(page.achievementBadge.innerHTML, '2')
  assert.equal(page.achievementBadge.style.display, 'block')
  assert.equal(log.mock.callCount(), 1)
})

test('a pending count response cannot restore a badge after confirmation', async (t) => {
  const storage = setup(t)
  const count = Promise.withResolvers()
  const read = Promise.withResolvers()
  const confirm = Promise.withResolvers()
  const popup = Promise.withResolvers()
  globalThis.confirmAchievement = () => {
    popup.resolve()
    return confirm.promise
  }
  const page = await loadPage(
    t,
    'account-a',
    (url) => (url.endsWith('/achievements/count') ? count.promise : mockFetch(0, read)(url)),
    true,
  )
  await popup.promise
  confirm.resolve({ value: true })
  await settle()
  read.resolve(new Response(null, { status: 204 }))
  await settle()
  count.resolve(Response.json({ count: 5 }))
  await settle()

  assert.equal(page.achievementBadge.style.display, 'none')
  assert.equal(JSON.parse(storage.get(`badge_cache_${t.name}:account-a_${achievementID}`)).count, 0)
})

test('legacy unscoped badge counts are ignored and expired counts are fetched again', async (t) => {
  const storage = setup(t)
  let now = 100_000
  t.mock.method(Date, 'now', () => now)
  storage.set(`badge_cache_${achievementID}`, JSON.stringify({ count: 9, timestamp: now }))
  const read = Promise.withResolvers()
  const first = await loadPage(t, 'account-a', mockFetch(2, read))
  assert.equal(first.achievementBadge.innerHTML, '2')
  assert.equal(first.request.mock.callCount(), 2)
  now += 60_000
  const next = await loadPage(t, 'account-a', mockFetch(0, read))
  assert.equal(next.achievementBadge.style.display, 'none')
  assert.equal(next.request.mock.callCount(), 2)
})

test('clearing the notification badge uses the same account-specific cache', async (t) => {
  const storage = setup(t)
  const read = Promise.withResolvers()
  const page = await loadPage(t, 'account-a', mockFetch(0, read, 7))
  const { clearSidebarBadge } = await import('../../assets/Layout/BadgeCache.js')
  clearSidebarBadge(notificationID)
  assert.equal(page.notificationBadge.style.display, 'none')
  assert.equal(
    JSON.parse(storage.get(`badge_cache_${t.name}:account-a_${notificationID}`)).count,
    0,
  )
  const next = await loadPage(t, 'account-a', mockFetch(0, read))
  assert.equal(next.notificationBadge.style.display, 'none')
  assert.equal(next.request.mock.callCount(), 0)
})

test('an invalid cached count is ignored instead of hiding a real unread badge', async (t) => {
  const storage = setup(t)
  storage.set(
    `badge_cache_${t.name}:account-a_${achievementID}`,
    JSON.stringify({ timestamp: Date.now() }),
  )
  const page = await loadPage(t, 'account-a', mockFetch(2, Promise.withResolvers()))
  assert.equal(page.achievementBadge.innerHTML, '2')
  assert.equal(page.request.mock.callCount(), 2)
})

test('counts and acknowledgments dated in the future do not suppress fresh requests', async (t) => {
  const storage = setup(t)
  const now = 100_000
  t.mock.method(Date, 'now', () => now)
  storage.set(
    `badge_cache_${t.name}:account-a_${achievementID}`,
    JSON.stringify({ count: 9, timestamp: now + 1 }),
  )
  storage.set(
    `badge_cache_${t.name}:account-a_${notificationID}_ack`,
    JSON.stringify({ id: 'future-ack', timestamp: now + 1 }),
  )
  const page = await loadPage(t, 'account-a', mockFetch(2, Promise.withResolvers(), 3))
  assert.equal(page.achievementBadge.innerHTML, '2')
  assert.equal(page.notificationBadge.innerHTML, '3')
  assert.equal(page.request.mock.callCount(), 2)
})

test('an ordinary cached count cannot override a fresh count response', async (t) => {
  const storage = setup(t)
  const count = Promise.withResolvers()
  const page = await loadPage(t, 'account-a', async (url) =>
    url.endsWith('/achievements/count') ? count.promise : Response.json({ total: 0 }),
  )
  const key = `badge_cache_${t.name}:account-a_${achievementID}`
  storage.set(key, JSON.stringify({ count: 0, timestamp: Date.now() }))
  count.resolve(Response.json({ count: 1 }))
  await settle()
  assert.equal(page.achievementBadge.innerHTML, '1')
  assert.equal(JSON.parse(storage.get(key)).count, 1)
})

test('a pre-acknowledgment response is discarded even after the cache expires', async (t) => {
  const storage = setup(t)
  let now = 100_000
  t.mock.method(Date, 'now', () => now)
  const count = Promise.withResolvers()
  const page = await loadPage(t, 'account-a', async (url) =>
    url.endsWith('/achievements/count') ? count.promise : Response.json({ total: 0 }),
  )
  const { clearSidebarBadge } = await import('../../assets/Layout/BadgeCache.js')
  clearSidebarBadge(achievementID)
  now += 60_001
  count.resolve(Response.json({ count: 5 }))
  await settle()
  assert.equal(page.achievementBadge.style.display, 'none')
  assert.equal(JSON.parse(storage.get(`badge_cache_${t.name}:account-a_${achievementID}`)).count, 0)

  const next = await loadPage(t, 'account-a', mockFetch(1, Promise.withResolvers()))
  assert.equal(next.achievementBadge.innerHTML, '1')
})

test('a failed acknowledgment write removes the stale count and remembers the acknowledgment', async (t) => {
  const storage = setup(t)
  const page = await loadPage(t, 'account-a', mockFetch(5, Promise.withResolvers()))
  assert.equal(page.achievementBadge.innerHTML, '5')
  t.mock.method(localStorage, 'setItem', () => {
    throw new Error('Storage quota exceeded')
  })
  const { BadgeCache, clearSidebarBadge } = await import('../../assets/Layout/BadgeCache.js')
  clearSidebarBadge(achievementID)
  assert.equal(page.achievementBadge.style.display, 'none')
  assert.equal(storage.has(`badge_cache_${t.name}:account-a_${achievementID}`), false)
  assert.equal(BadgeCache.get(achievementID), 0)
})
