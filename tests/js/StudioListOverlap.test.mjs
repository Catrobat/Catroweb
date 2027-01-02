import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const modules = new Map([
  ['@hotwired/stimulus', 'export class Controller {}'],
  ['../../Components/ClipboardHelper', 'export function shareOrCopy() {}'],
  [
    '../../Components/HtmlEscape',
    'export const escapeHtml = (s) => String(s); export const escapeAttr = (s) => String(s);',
  ],
  ['../../Layout/ImageVariants', 'export function buildPictureHTML() { return "" }'],
  [
    '../../Layout/Snackbar',
    'export const SnackbarDuration = { error: 5000 }; export function showSnackbar(_id, text) { globalThis.onMessage?.(text) } export function replaceSnackbar(_id, text) { globalThis.onMessage?.(text) }',
  ],
  [
    '../../Security/AccountStateErrorHandler',
    'export async function handleAccountState403(_response, _translations, text) { globalThis.onMessage?.("403: " + text) }',
  ],
  ['../../Api/AcceptLanguage', 'export default class { get() { return "en" } }'],
])

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../../Components/PendingButton') {
      return next(`${specifier}.js`, context)
    }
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

function makeElement() {
  let html = ''
  return {
    get innerHTML() {
      return html
    },
    set innerHTML(value) {
      html = value
      if (value === '') {
        this.children = []
      }
    },
    style: { display: '' },
    children: [],
    dataset: {},
    classList: { add() {}, remove() {} },
    querySelector: () => null,
    querySelectorAll: () => [],
    appendChild(el) {
      this.children.push(el)
    },
    insertAdjacentHTML(_pos, content) {
      this.children.push(content)
    },
  }
}

globalThis.window = { location: { origin: 'https://share.catrobat.org' } }
globalThis.document = {
  createElement: () => makeElement(),
  getElementById: () => null,
  addEventListener: () => {},
  removeEventListener: () => {},
}
globalThis.CSS = { escape: (s) => s }

const { default: ProjectListController } = await import(
  '../../assets/controllers/studio/project-list_controller.js'
)
const { default: OverviewController } = await import(
  '../../assets/controllers/studio/overview_controller.js'
)
hooks.deregister()

function deferred() {
  let resolve
  const promise = new Promise((r) => {
    resolve = r
  })
  return { promise, resolve }
}

test('project-list reloadProjects ignores an in-flight loadMore response and keeps hasMore on reload failure', async () => {
  const page2Deferred = deferred()
  const reloadDeferred = deferred()
  let callIndex = 0

  globalThis.fetch = () => {
    callIndex++
    if (callIndex === 1) return page2Deferred.promise
    return reloadDeferred.promise
  }

  const controller = new ProjectListController()
  controller.projectsUrlValue = '/api/studios/1/projects'
  controller.userRoleValue = 'admin'
  controller.isLoggedInValue = true
  controller.element = { dataset: {} }
  controller.containerTarget = makeElement()
  controller.containerTarget.children.push({ id: 'existing-1' })
  controller.noProjectsTarget = makeElement()
  const button = { disabled: false }
  controller.loadMoreTarget = { ...makeElement(), querySelector: () => button }
  controller.cursor = 'cursor-1'
  controller.hasMore = true

  const loadMorePromise = controller.loadProjects()
  assert.equal(button.disabled, true)

  const reloadPromise = controller.reloadProjects()
  assert.equal(controller.containerTarget.children.length, 0)

  // Stale load-more settles while reload is still pending: must be ignored and must not clear loading/disabled.
  page2Deferred.resolve({
    ok: true,
    json: async () => ({
      data: [{ id: 'stale-2', name: 'Stale' }],
      has_more: false,
      next_cursor: null,
    }),
  })
  await loadMorePromise
  assert.equal(controller.loading, true)
  assert.equal(button.disabled, true)

  reloadDeferred.resolve({
    ok: true,
    json: async () => ({
      data: [{ id: 'fresh-1', name: 'Fresh' }],
      has_more: true,
      next_cursor: 'cursor-2',
    }),
  })
  await reloadPromise

  assert.equal(controller.containerTarget.children.length, 1)
  assert.equal(controller.cursor, 'cursor-2')
  assert.equal(controller.hasMore, true)
  assert.equal(button.disabled, false)

  // If a subsequent reload fails, hasMore and loadMore display remain intact so the user can retry.
  controller.loadMoreTarget.style.display = 'block'
  globalThis.fetch = async () => ({ ok: false, status: 500 })
  await controller.reloadProjects()
  assert.equal(controller.hasMore, true)
  assert.equal(controller.loadMoreTarget.style.display, 'block')
})

test('project-list reloadProjects ignores a stale response whose json() settles after reload', async () => {
  const staleJsonDeferred = deferred()
  const reloadDeferred = deferred()
  let callIndex = 0

  globalThis.fetch = () => {
    callIndex++
    if (callIndex === 1) {
      return Promise.resolve({
        ok: true,
        json: () => staleJsonDeferred.promise,
      })
    }
    return reloadDeferred.promise
  }

  const controller = new ProjectListController()
  controller.projectsUrlValue = '/api/studios/1/projects'
  controller.userRoleValue = 'admin'
  controller.isLoggedInValue = true
  controller.element = { dataset: {} }
  controller.containerTarget = makeElement()
  controller.noProjectsTarget = makeElement()
  const button = { disabled: false }
  controller.loadMoreTarget = { ...makeElement(), querySelector: () => button }
  controller.cursor = 'cursor-1'
  controller.hasMore = true

  const loadMorePromise = controller.loadProjects()
  await Promise.resolve()

  const reloadPromise = controller.reloadProjects()
  reloadDeferred.resolve({
    ok: true,
    json: async () => ({
      data: [{ id: 'fresh-1', name: 'Fresh' }],
      has_more: true,
      next_cursor: 'cursor-2',
    }),
  })
  await reloadPromise

  staleJsonDeferred.resolve({
    data: [{ id: 'stale-2', name: 'Stale' }],
    has_more: false,
    next_cursor: null,
  })
  await loadMorePromise

  assert.equal(controller.containerTarget.children.length, 1)
  assert.equal(controller.cursor, 'cursor-2')
  assert.equal(controller.hasMore, true)
})

test('project-list removeProject shows empty state when removing the last project', async (t) => {
  globalThis.fetch = async () => ({ ok: true })
  const countEl = { textContent: '(0)' }
  const prevGetElementById = globalThis.document.getElementById
  globalThis.document.getElementById = (id) => (id === 'projects-count' ? countEl : null)
  t.after(() => {
    globalThis.document.getElementById = prevGetElementById
  })

  const controller = new ProjectListController()
  controller.removeProjectUrlValue = '/api/studios/1/projects/__PROJECT_ID__'
  controller.containerTarget = makeElement()
  controller.noProjectsTarget = makeElement()
  controller.noProjectsTarget.style.display = 'none'
  controller.hasNoProjectsTarget = true
  controller.hasMore = false

  const card = makeElement()
  card.remove = () => {
    controller.containerTarget.children.length = 0
  }
  controller.containerTarget.children.push(card)
  controller.containerTarget.querySelector = () => card

  await controller.removeProject('project-1')

  assert.equal(controller.containerTarget.children.length, 0)
  assert.equal(controller.noProjectsTarget.style.display, 'block')
  assert.equal(countEl.textContent, '(0)')
})

test('overview quick consecutive joins do not skip the second My Studios reload', async () => {
  const myStudiosFirst = deferred()
  const myStudiosSecond = deferred()
  let myFetchCount = 0

  globalThis.fetch = (url) => {
    if (String(url).endsWith('/join')) {
      return Promise.resolve({ ok: true })
    }
    myFetchCount++
    if (myFetchCount === 1) return myStudiosFirst.promise
    return myStudiosSecond.promise
  }

  const controller = new OverviewController()
  controller.apiBaseUrlValue = '/api'
  controller.studioDetailsPathValue = '/app/studio/__ID__'
  controller.isLoggedInValue = true
  controller.userIdValue = 'user-1'
  controller.translations = {
    noJoined: 'None',
    admin: 'Admin',
    pending: 'Pending',
    public: 'Public',
    private: 'Private',
    members: 'members',
    projects: 'projects',
    open: 'Open',
    share: 'Share',
    leave: 'Leave',
    cancelRequest: 'Cancel',
  }
  controller.element = { querySelector: () => null, querySelectorAll: () => [], dataset: {} }
  controller.myStudiosTarget = makeElement()
  controller.exploreStudiosTarget = makeElement()
  controller.loadMoreMyTarget = makeElement()
  controller.hasMyStudiosTarget = true
  controller.hasLoadMoreMyTarget = true
  controller.myGeneration = 0
  controller.myLoading = false
  controller.hasMoreMy = true
  controller.myCursor = null
  controller._bindCardEvents = () => {}

  const joinA = controller._joinStudio('studio-a')
  // Wait a microtask so join POST resolves and first _fetchMyStudios starts
  await Promise.resolve()
  await Promise.resolve()
  assert.equal(myFetchCount, 1)

  const joinB = controller._joinStudio('studio-b')
  await Promise.resolve()
  await Promise.resolve()
  assert.equal(myFetchCount, 2)

  // Second reload settles with both Studio A and Studio B
  myStudiosSecond.resolve({
    ok: true,
    json: async () => ({
      data: [
        { id: 'studio-a', name: 'Studio A' },
        { id: 'studio-b', name: 'Studio B' },
      ],
      has_more: false,
      next_cursor: null,
    }),
  })
  await joinB

  // Stale first reload settles with only Studio A: must be ignored
  myStudiosFirst.resolve({
    ok: true,
    json: async () => ({
      data: [{ id: 'studio-a', name: 'Studio A' }],
      has_more: false,
      next_cursor: null,
    }),
  })
  await joinA

  assert.equal(controller.myStudiosTarget.children.length, 2)
  assert.equal(controller.myLoading, false)
})

for (const [action, isLeave] of [
  ['leave', true],
  ['cancelled join request', false],
]) {
  for (const [reason, answer, message] of [
    ['is refused', async () => ({ ok: false, status: 403 }), '403: Error'],
    ['fails on the server', async () => ({ ok: false, status: 500 }), 'Error'],
    [
      'does not reach the server',
      async () => {
        throw new TypeError('Failed to fetch')
      },
      'Error',
    ],
  ]) {
    test(`overview shows a message and keeps the card when a ${action} ${reason}`, async (t) => {
      const messages = []
      let removed = false
      globalThis.onMessage = (text) => messages.push(text)
      t.after(() => delete globalThis.onMessage)
      t.mock.method(console, 'error', () => {})
      globalThis.fetch = answer

      const controller = new OverviewController()
      controller.apiBaseUrlValue = '/api'
      controller.isLoggedInValue = true
      controller.translations = { error: 'Error', banned: 'Banned' }
      controller._removeCardFromMyStudios = () => {
        removed = true
      }

      await controller._removeMembership('studio-a', isLeave)

      assert.deepEqual(messages, [message])
      assert.equal(removed, false)
    })
  }
}

test('overview tells an admin that they cannot leave the studio', async (t) => {
  const messages = []
  globalThis.onMessage = (text) => messages.push(text)
  t.after(() => delete globalThis.onMessage)
  globalThis.fetch = async () => ({ ok: false, status: 422 })

  const controller = new OverviewController()
  controller.apiBaseUrlValue = '/api'
  controller.isLoggedInValue = true
  controller.translations = { error: 'Error', adminsCannotLeave: 'Admins cannot leave' }

  await controller._removeMembership('studio-a', true)

  assert.deepEqual(messages, ['Admins cannot leave'])
})

for (const [list, load] of [
  ['My Studios', (controller) => controller._fetchMyStudios()],
  ['Explore Studios', (controller) => controller._fetchExploreStudios()],
]) {
  for (const [reason, answer] of [
    ['fails on the server', async () => ({ ok: false, status: 500 })],
    [
      'does not reach the server',
      async () => {
        throw new TypeError('Failed to fetch')
      },
    ],
  ]) {
    test(`overview shows a message when loading ${list} ${reason}`, async (t) => {
      const messages = []
      globalThis.onMessage = (text) => messages.push(text)
      t.after(() => delete globalThis.onMessage)
      t.mock.method(console, 'error', () => {})
      globalThis.fetch = answer

      const controller = new OverviewController()
      controller.apiBaseUrlValue = '/api'
      controller.isLoggedInValue = true
      controller.userIdValue = 'user-1'
      controller.translations = { error: 'Error' }
      controller.myStudiosTarget = makeElement()
      controller.exploreStudiosTarget = makeElement()
      controller.myGeneration = 0
      controller.exploreGeneration = 0
      controller.hasMoreMy = true
      controller.hasMoreExplore = true

      await load(controller)

      assert.deepEqual(messages, ['Error'])
    })
  }
}

for (const [list, loggedIn, target, retryTarget, load, retry, more, endpoint] of [
  [
    'My Studios',
    true,
    'myStudios',
    'myStudiosRetry',
    '_fetchMyStudios',
    'retryMyStudios',
    'loadMoreMy',
    '/api/users/user-1/studios',
  ],
  [
    'Explore Studios',
    true,
    'exploreStudios',
    'exploreStudiosRetry',
    '_fetchExploreStudios',
    'retryExploreStudios',
    'loadMore',
    '/api/studios',
  ],
  [
    'guest Explore Studios',
    false,
    'studiosList',
    'exploreStudiosRetry',
    '_fetchExploreStudios',
    'retryExploreStudios',
    'loadMore',
    '/api/studios',
  ],
]) {
  test(`overview retries the first page of ${list} after request and render failures`, async (t) => {
    t.mock.method(console, 'error', () => {})
    const requests = []
    globalThis.fetch = async (url) => {
      requests.push(new URL(url, 'https://example.test'))
      if (requests.length === 1 || requests.length === 4) {
        return new Response(null, { status: 503 })
      }
      const data =
        requests.length === 2
          ? [{ id: 'partial' }, { id: 'invalid', description: 42 }]
          : [{ id: 'first' }]
      return Response.json({ data, has_more: true, next_cursor: 'page-2' })
    }

    const controller = new OverviewController()
    const container = makeElement()
    const control = { hidden: true }
    const pagination = { style: { display: 'none' } }
    const button = { disabled: false }
    Object.assign(controller, {
      apiBaseUrlValue: '/api',
      studioDetailsPathValue: '/app/studio/__ID__',
      isLoggedInValue: loggedIn,
      userIdValue: 'user-1',
      element: { dataset: {} },
      hasMoreMy: true,
      hasMoreExplore: true,
      [`${target}Target`]: container,
      [`${retryTarget}Target`]: control,
      [`${more}Target`]: pagination,
      hasLoadMoreMyTarget: target === 'myStudios',
      hasLoadMoreTarget: target !== 'myStudios',
      hasMyStudiosRetryTarget: target === 'myStudios',
      hasExploreStudiosRetryTarget: target !== 'myStudios',
      _bindCardEvents() {},
    })
    controller._readTranslations()

    await controller[load]()
    assert.equal(control.hidden, false)
    assert.equal(pagination.style.display, 'none')

    const event = { currentTarget: button }
    const retrying = controller[retry](event)
    assert.equal(button.disabled, true)
    await controller[retry](event)
    await retrying
    assert.equal(control.hidden, false)
    assert.equal(button.disabled, false)
    assert.equal(container.children.length, 0)

    await controller[retry](event)
    assert.equal(control.hidden, true)
    assert.equal(pagination.style.display, '')
    assert.equal(container.children.length, 1)

    await controller[more]()
    assert.equal(control.hidden, true)
    assert.equal(pagination.style.display, '')
    assert.equal(container.children.length, 1)
    assert.deepEqual(
      requests.map((url) => url.pathname),
      Array(4).fill(endpoint),
    )
    assert.deepEqual(
      requests.map((url) => url.searchParams.get('cursor')),
      [null, null, null, 'page-2'],
    )
  })
}

test('a failed My Studios refresh after joining swaps Load more for Try again', async (t) => {
  t.mock.method(console, 'error', () => {})
  const requests = []
  globalThis.fetch = async (url, { method }) => {
    requests.push([method, url])
    if (method === 'POST') return new Response(null, { status: 204 })
    if (requests.length === 3) return new Response(null, { status: 503 })
    return Response.json({ data: [{ id: 'studio-1' }], has_more: true, next_cursor: 'page-2' })
  }

  const controller = new OverviewController()
  const retry = { hidden: true }
  const pagination = { style: { display: 'none' } }
  Object.assign(controller, {
    apiBaseUrlValue: '/api',
    studioDetailsPathValue: '/app/studio/__ID__',
    isLoggedInValue: true,
    userIdValue: 'user-1',
    element: makeElement(),
    myGeneration: 0,
    exploreGeneration: 0,
    hasMoreMy: true,
    hasMoreExplore: true,
    hasMyStudiosTarget: true,
    myStudiosTarget: makeElement(),
    exploreStudiosTarget: makeElement(),
    hasMyStudiosRetryTarget: true,
    myStudiosRetryTarget: retry,
    hasLoadMoreMyTarget: true,
    loadMoreMyTarget: pagination,
    _bindCardEvents() {},
  })
  controller._readTranslations()

  await controller._fetchMyStudios()
  assert.equal(pagination.style.display, '')
  assert.equal(retry.hidden, true)

  await controller._joinStudio('studio-1')
  assert.equal(pagination.style.display, 'none')
  assert.equal(retry.hidden, false)

  await controller.retryMyStudios({ currentTarget: { disabled: false } })
  assert.equal(pagination.style.display, '')
  assert.equal(retry.hidden, true)
  assert.deepEqual(requests, [
    ['GET', '/api/users/user-1/studios?limit=20'],
    ['POST', '/api/studios/studio-1/join'],
    ['GET', '/api/users/user-1/studios?limit=20'],
    ['GET', '/api/studios?limit=20'],
    ['GET', '/api/users/user-1/studios?limit=20'],
  ])
})

test('overview ignores duplicate join and leave requests while one is in flight', async () => {
  const joinRequest = deferred()
  const leaveRequest = deferred()
  let joinCalls = 0
  let leaveCalls = 0

  globalThis.fetch = (url) => {
    if (String(url).endsWith('/join')) {
      joinCalls++
      return joinRequest.promise
    }
    if (String(url).endsWith('/leave')) {
      leaveCalls++
      return leaveRequest.promise
    }
    return Promise.resolve({ ok: true, json: async () => ({ data: [], has_more: false }) })
  }

  const membershipButton = { disabled: false }
  const controller = new OverviewController()
  controller.apiBaseUrlValue = '/api'
  controller.isLoggedInValue = true
  controller.userIdValue = 'user-1'
  controller.translations = { error: 'Error', noJoined: 'None' }
  controller.element = {
    querySelector: () => null,
    querySelectorAll: () => [membershipButton],
    dataset: {},
  }
  controller.myStudiosTarget = makeElement()
  controller.exploreStudiosTarget = makeElement()
  controller.myGeneration = 0
  controller.exploreGeneration = 0

  const first = controller._joinStudio('studio-1')
  const duplicateJoin = controller._joinStudio('studio-1')
  const duplicateLeave = controller._removeMembership('studio-1', true)

  assert.equal(joinCalls, 1)
  assert.equal(leaveCalls, 0)
  assert.equal(membershipButton.disabled, true)

  joinRequest.resolve({ ok: false, status: 409 })
  await Promise.all([first, duplicateJoin, duplicateLeave])
  assert.equal(membershipButton.disabled, false)

  const firstLeave = controller._removeMembership('studio-1', true)
  const secondLeave = controller._removeMembership('studio-1', true)
  const joinDuringLeave = controller._joinStudio('studio-1')

  assert.equal(leaveCalls, 1)
  assert.equal(joinCalls, 1)
  assert.equal(membershipButton.disabled, true)

  leaveRequest.resolve({ ok: true })
  await Promise.all([firstLeave, secondLeave, joinDuringLeave])
  assert.equal(membershipButton.disabled, false)

  const postLeaveJoin = controller._joinStudio('studio-1')
  assert.equal(joinCalls, 2)
  await postLeaveJoin
})
