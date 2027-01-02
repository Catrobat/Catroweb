import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const mocks = new Map([
  [
    'bootstrap',
    `export class Modal {
      static getOrCreateInstance(element) {
        return (element.modal ??= { show: () => element.openings++ })
      }
    }
    export class Tab {
      constructor(element) { this.element = element }
      static getOrCreateInstance(element) { return new Tab(element) }
      show() { globalThis.showReactionTab(this.element) }
    }`,
  ],
  [
    '../Api/ApiHelper',
    `export function ApiDeleteFetch() {}
    export class ApiFetch {
      generateAuthenticatedFetch() { return Promise.resolve({ ok: true, status: 201 }) }
    }`,
  ],
  ['../Api/ProjectApi', 'export default class ProjectApi {}'],
  ['../Layout/Snackbar', 'export const SnackbarDuration = {}; export function showSnackbar() {}'],
  ['sweetalert2', 'export default { fire() {} }'],
])

registerHooks({
  resolve(specifier, context, next) {
    if (mocks.has(specifier) || specifier.startsWith('@material/')) {
      return {
        url: `data:text/javascript,${encodeURIComponent(mocks.get(specifier) ?? '')}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    return next(specifier === '../Components/HtmlEscape' ? `${specifier}.js` : specifier, context)
  },
})

globalThis.document = { addEventListener() {} }
// The hooks stay registered: the error alert imports sweetalert2 only when it is shown.
const { Project } = await import('../../assets/Project/Project.js')

const TABS = ['all', 'thumbs-up', 'smile', 'love', 'wow']
const TYPE_IDS = { thumbs_up: 1, smile: 2, love: 3, wow: 4 }

class FakeElement {
  constructor(id = '') {
    this.id = id
    this.children = []
    this.listeners = {}
    this.style = {}
    this.dataset = {}
    this.textContent = ''
    this.hidden = false
    this.disabled = false
    this.openings = 0
    const classes = new Set()
    this.classList = {
      add: (name) => classes.add(name),
      remove: (name) => classes.delete(name),
      contains: (name) => classes.has(name),
      toggle: (name, force) => (force ? classes.add(name) : classes.delete(name)),
    }
  }

  set innerHTML(html) {
    if (html === '') this.children = []
  }

  appendChild(child) {
    this.children.push(child)
    return child
  }

  addEventListener(type, listener) {
    this.listeners[type] ??= []
    this.listeners[type].push(listener)
  }

  dispatch(type) {
    for (const listener of this.listeners[type] ?? []) listener.call(this, { preventDefault() {} })
  }

  click() {
    this.dispatch('click')
  }

  querySelector() {
    return null
  }

  querySelectorAll() {
    return []
  }

  contains(node) {
    return node === this || this.children.some((child) => child.contains?.(node))
  }

  focus() {
    globalThis.document.activeElement = this
  }

  setAttribute() {}
}

// The repository's semantics: distinct users ordered by id, `limit + 1` for has_more, the last user's id as
// cursor, every type of a user on one entry; a type filter limits both the users and their types. A `hidden`
// account is left out of the list but still counted in the summary.
function reactionsApi(reactions) {
  const usersPage = (url) => {
    const params = new URL(url, 'https://share.catrobat.org').searchParams
    const limit = Number(params.get('limit'))
    const type = params.get('type')
    const cursor = params.get('cursor')
    const matching = reactions.filter(
      (reaction) => !reaction.hidden && (!type || reaction.type === type),
    )
    const ids = [...new Set(matching.map((reaction) => reaction.user))]
      .sort()
      .filter((id) => !cursor || id > cursor)
    const page = ids.slice(0, limit)
    const hasMore = ids.length > limit
    return {
      data: page.map((id) => ({
        user: { id, username: `user ${id}`, avatar: null },
        types: matching
          .filter((reaction) => reaction.user === id)
          .map((reaction) => reaction.type)
          .sort((a, b) => TYPE_IDS[a] - TYPE_IDS[b]),
        reacted_at: '2026-12-27T10:00:00+00:00',
      })),
      next_cursor: hasMore ? page.at(-1) : null,
      has_more: hasMore,
    }
  }
  const summary = () => {
    const counts = { thumbs_up: 0, smile: 0, love: 0, wow: 0 }
    for (const reaction of reactions) counts[reaction.type]++
    return {
      total: reactions.length,
      ...counts,
      user_reactions: [],
      active_types: Object.keys(counts).filter((type) => counts[type] > 0),
    }
  }
  return { usersPage, summary }
}

function json(body, status = 200) {
  return { ok: status >= 200 && status < 300, status, json: async () => body }
}

async function setup(t, reactions, holdSummary = false) {
  const elements = new Map()
  const element = (id) => {
    if (!elements.has(id)) elements.set(id, new FakeElement(id))
    return elements.get(id)
  }
  const byHash = (selector) => element(selector.replace(/^.*#/, '').split(' ')[0])

  for (const suffix of ['', '-small']) {
    const detailButton = new FakeElement()
    detailButton.dataset.likeType = '4'
    const detail = element(`project-like-detail${suffix}`)
    detail.querySelectorAll = () => [detailButton]
    detail.querySelector = () => detailButton
    element(`project-like${suffix}`).querySelector = byHash
  }
  element('project-like-modal').querySelector = byHash
  element('project-reactions-show-more').hidden = true
  const tabButtons = TABS.map((tab) => {
    const button = element(`${tab}-tab`)
    const count = new FakeElement()
    button.querySelector = () => count
    button.parentElement = new FakeElement()
    return button
  })
  let activeTab = element('all-tab')
  // Like Bootstrap: showing the active tab again fires nothing.
  globalThis.showReactionTab = (button) => {
    if (button === activeTab) return
    activeTab = button
    button.dispatch('shown.bs.tab')
  }

  globalThis.document = {
    readyState: 'complete',
    body: new FakeElement('body'),
    getElementById: element,
    querySelector: (selector) =>
      selector.startsWith('#reaction-modal-tab') ? element('all-tab') : null,
    querySelectorAll: (selector) => (selector === '#reaction-modal-tab button' ? tabButtons : []),
    createElement: () => new FakeElement(),
  }
  globalThis.sessionStorage = { getItem: () => null }
  const errors = t.mock.method(console, 'error', () => {})
  t.after(() => {
    delete globalThis.document
    delete globalThis.sessionStorage
    delete globalThis.showReactionTab
  })

  const api = reactionsApi(reactions)
  const requests = []
  // Requests wait in `held` (users) or `heldSummaries` while `hold` or `holdSummary` is on, so a test decides when
  // (and how) each one answers. A summary is taken when it is requested, as the server would.
  const server = {
    requests,
    held: [],
    hold: false,
    fail: 0,
    heldSummaries: [],
    holdSummary,
    summaries: 0,
    failSummary: 0,
  }
  t.mock.method(globalThis, 'fetch', (url) => {
    if (url === '/api/projects/1/reactions') {
      server.summaries++
      const summary = server.failSummary-- > 0 ? json({}, 500) : json(api.summary())
      if (!server.holdSummary) return Promise.resolve(summary)
      const response = Promise.withResolvers()
      server.heldSummaries.push({ respond: () => response.resolve(summary) })
      return response.promise
    }
    requests.push(new URL(url, 'https://share.catrobat.org').searchParams)
    const answer = () => (server.fail-- > 0 ? json({}, 500) : json(api.usersPage(url)))
    if (!server.hold) return Promise.resolve(answer())
    const response = Promise.withResolvers()
    server.held.push({ respond: () => response.resolve(answer()) })
    return response.promise
  })

  Project({
    projectId: '1',
    userRole: 'user',
    loginUrl: '/app/login',
    apiReactionUrl: '/api/projects/1/reaction',
    apiReactionsUrl: '/api/projects/1/reactions',
    apiReactionsUsersUrl: '/api/projects/1/reactions/users',
    likeActionAdd: 'add',
    likeActionRemove: 'remove',
    profileUrl: '/app/user/USERID',
    wowWhite: 'wow_white.svg',
    wowBlack: 'wow_black.svg',
    reactionsText: 'reactions',
  })
  await settle()

  const tab = (name) => ({
    users: element(`${name}-tab-content`).children.map((row) => row.children[0].textContent),
    count: element(`${name}-tab`).querySelector().textContent,
    visible: element(`${name}-tab`).parentElement.style.display !== 'none',
  })
  return {
    server,
    errors: () => errors.mock.callCount(),
    tab,
    open: () => element('project-like-counter').click(),
    close: () => element('project-like-modal').dispatch('hide.bs.modal'),
    active: () => activeTab.id.replace(/-tab$/, ''),
    focused: () => globalThis.document.activeElement?.id,
    element,
    switchTo: (name) => globalThis.showReactionTab(element(`${name}-tab`)),
    showMore: element('project-reactions-show-more'),
    modal: element('project-like-modal'),
    react: () => element('project-like-detail').querySelector().click(),
    rows: (name) => element(`${name}-tab-content`).children,
  }
}

const settle = () => new Promise(setImmediate)
const userId = (n) => `${n.toString(16).padStart(8, '0')}-0000-4000-8000-000000000000`
const users = (from, count, type) =>
  Array.from({ length: count }, (_, i) => ({ user: userId(from + i), type }))

test('exactly 100 users load at once and fill every tab without another request', async (t) => {
  const dialog = await setup(t, [...users(0, 60, 'love'), ...users(60, 40, 'smile')])

  dialog.open()
  await settle()

  assert.equal(dialog.modal.openings, 1)
  assert.equal(dialog.server.requests.length, 1)
  assert.equal(dialog.server.requests[0].get('limit'), '100')
  assert.equal(dialog.server.requests[0].has('cursor'), false)
  assert.equal(dialog.tab('all').users.length, 100)
  assert.equal(dialog.tab('all').count, 100)
  assert.deepEqual(
    [dialog.tab('love').count, dialog.tab('love').users.length, dialog.tab('love').visible],
    [60, 60, true],
  )
  assert.deepEqual([dialog.tab('smile').count, dialog.tab('smile').users.length], [40, 40])
  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], [0, false])
  assert.equal(dialog.showMore.hidden, true)

  dialog.switchTo('love')
  await settle()
  assert.equal(dialog.server.requests.length, 1)
  assert.equal(dialog.showMore.hidden, true)
})

test('the 101st user loads with the cursor of the first page', async (t) => {
  const dialog = await setup(t, users(0, 101, 'love'))

  dialog.open()
  await settle()
  assert.equal(dialog.tab('all').users.length, 100)
  assert.equal(dialog.tab('all').count, '')
  assert.deepEqual([dialog.tab('love').count, dialog.tab('love').visible], ['', true])
  assert.equal(dialog.showMore.hidden, false)

  dialog.showMore.click()
  await settle()

  assert.equal(dialog.server.requests[1].get('cursor'), userId(99))
  assert.equal(dialog.tab('all').users.length, 101)
  assert.equal(dialog.tab('all').users.at(-1), `user ${userId(100)}`)
  assert.equal(dialog.tab('all').count, 101)
  assert.equal(dialog.showMore.hidden, true)
})

test('a reaction type used only beyond the first page keeps its tab and loads it', async (t) => {
  const dialog = await setup(t, [...users(0, 100, 'love'), ...users(100, 1, 'wow')])

  dialog.open()
  await settle()
  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], ['', true])
  assert.deepEqual(dialog.tab('wow').users, [])

  dialog.switchTo('wow')
  await settle()

  assert.equal(dialog.server.requests[1].get('type'), 'wow')
  assert.equal(dialog.server.requests[1].has('cursor'), false)
  assert.deepEqual(dialog.tab('wow').users, [`user ${userId(100)}`])
  assert.equal(dialog.tab('wow').count, 1)
  assert.equal(dialog.showMore.hidden, true)
})

test('a user with several reactions at the page boundary is listed once with all of them', async (t) => {
  const dialog = await setup(t, [
    ...users(0, 99, 'love'),
    { user: userId(99), type: 'thumbs_up' },
    { user: userId(99), type: 'wow' },
    { user: userId(100), type: 'smile' },
  ])

  dialog.open()
  await settle()
  dialog.showMore.click()
  await settle()

  const all = dialog.tab('all').users
  assert.equal(all.length, 101)
  assert.equal(new Set(all).size, 101)
  const boundaryUser = dialog.rows('all')[99].children[1].children.map((icon) => icon.className)
  assert.deepEqual(boundaryUser, ['material-icons md-18 thumbs-up', 'wow wow-reaction-modal'])
  // The type tabs are not loaded yet: offered, without a number
  assert.deepEqual(
    ['thumbs-up', 'smile', 'love', 'wow'].map((name) => [
      dialog.tab(name).count,
      dialog.tab(name).visible,
    ]),
    [
      ['', true],
      ['', true],
      ['', true],
      ['', true],
    ],
  )
})

test('a failed later page keeps the loaded users and Show more retries the same cursor', async (t) => {
  const dialog = await setup(t, users(0, 101, 'love'))
  dialog.open()
  await settle()

  dialog.server.fail = 1
  dialog.showMore.click()
  await settle()
  assert.equal(dialog.errors(), 1)
  assert.equal(dialog.tab('all').users.length, 100)
  assert.equal(dialog.showMore.hidden, false)
  assert.equal(dialog.showMore.disabled, false)

  dialog.showMore.click()
  await settle()
  assert.deepEqual(
    dialog.server.requests.slice(1).map((params) => params.get('cursor')),
    [userId(99), userId(99)],
  )
  assert.equal(dialog.tab('all').users.length, 101)
})

test('a failed first page of a tab can be retried', async (t) => {
  const dialog = await setup(t, [...users(0, 100, 'love'), ...users(100, 1, 'wow')])
  dialog.open()
  await settle()

  dialog.server.fail = 1
  dialog.switchTo('wow')
  await settle()
  assert.equal(dialog.errors(), 1)
  assert.equal(dialog.showMore.hidden, false)

  dialog.showMore.click()
  await settle()
  assert.deepEqual(dialog.tab('wow').users, [`user ${userId(100)}`])
  assert.equal(dialog.showMore.hidden, true)
})

test('clicking Show more again while a page loads sends no second request', async (t) => {
  const dialog = await setup(t, users(0, 150, 'love'))
  dialog.open()
  await settle()

  dialog.server.hold = true
  dialog.showMore.click()
  assert.equal(dialog.showMore.disabled, true)
  dialog.showMore.click()
  dialog.showMore.click()
  assert.equal(dialog.server.requests.length, 2)

  dialog.server.held[0].respond()
  await settle()
  assert.equal(dialog.tab('all').users.length, 150)
  assert.equal(new Set(dialog.tab('all').users).size, 150)
  assert.equal(dialog.showMore.disabled, false)
  assert.equal(dialog.showMore.hidden, true)
})

test('a page that answers after a tab switch lands in its own tab', async (t) => {
  const dialog = await setup(t, [...users(0, 120, 'love'), ...users(120, 5, 'wow')])
  dialog.open()
  await settle()

  dialog.server.hold = true
  dialog.showMore.click()
  dialog.switchTo('wow')
  assert.equal(dialog.showMore.hidden, true)
  const [allPage, wowPage] = dialog.server.held

  wowPage.respond()
  await settle()
  assert.equal(dialog.tab('wow').users.length, 5)
  assert.equal(dialog.tab('all').users.length, 100)

  allPage.respond()
  await settle()
  assert.equal(dialog.tab('all').users.length, 125)
  assert.equal(dialog.tab('wow').users.length, 5)
  assert.equal(dialog.showMore.hidden, true)
})

test('reopening the dialog drops a page of the earlier opening and starts again', async (t) => {
  const dialog = await setup(t, [...users(0, 120, 'love'), ...users(120, 5, 'wow')])
  dialog.open()
  await settle()

  dialog.server.hold = true
  dialog.showMore.click()
  dialog.switchTo('wow')
  const [staleAll, staleWow] = dialog.server.held

  dialog.close()
  dialog.open()
  dialog.server.held[2].respond()
  await settle()
  staleAll.respond()
  staleWow.respond()
  await settle()

  assert.equal(dialog.server.requests[3].has('cursor'), false)
  assert.equal(dialog.modal.openings, 2)
  assert.equal(dialog.tab('all').users.length, 100)
  assert.deepEqual(dialog.tab('wow').users, [])
  assert.equal(dialog.showMore.hidden, false)
  assert.equal(dialog.showMore.disabled, false)
  assert.equal(dialog.errors(), 0)
})

test('the tab counts follow the summary after the user reacts', async (t) => {
  const reactions = users(0, 3, 'love')
  const dialog = await setup(t, reactions)
  dialog.open()
  await settle()
  assert.equal(dialog.tab('wow').visible, false)

  reactions.push({ user: userId(3), type: 'wow' })
  dialog.react()
  await settle()
  dialog.open()
  await settle()

  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], [1, true])
  assert.deepEqual(dialog.tab('wow').users, [`user ${userId(3)}`])
  assert.equal(dialog.tab('all').count, 4)
})

test('a reaction type added after the page loaded gets its tab from the users', async (t) => {
  const reactions = users(0, 3, 'love')
  const dialog = await setup(t, reactions)
  // Someone else reacts; this page's summary still says no wow
  reactions.push({ user: userId(3), type: 'wow' })

  dialog.open()
  await settle()

  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], [1, true])
  assert.deepEqual(dialog.tab('wow').users, [`user ${userId(3)}`])
})

test('a reaction type removed after the page loaded loses its tab', async (t) => {
  const reactions = [...users(0, 3, 'love'), { user: userId(3), type: 'wow' }]
  const dialog = await setup(t, reactions)
  reactions.pop()

  dialog.open()
  await settle()

  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], [0, false])
  assert.equal(dialog.tab('all').count, 3)
})

test('a summary still loading when the dialog opens changes nothing the users show', async (t) => {
  const reactions = users(0, 3, 'love')
  const dialog = await setup(t, reactions)

  dialog.server.holdSummary = true
  reactions.push({ user: userId(3), type: 'wow' })
  dialog.react()
  await settle()
  dialog.open()
  await settle()
  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], [1, true])

  dialog.server.heldSummaries[0].respond()
  await settle()
  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], [1, true])
  assert.equal(dialog.tab('all').count, 4)
})

test('with more than 100 users the summary offers the types not loaded yet, once it arrives', async (t) => {
  const dialog = await setup(t, [...users(0, 100, 'love'), ...users(100, 1, 'wow')])

  dialog.server.holdSummary = true
  dialog.open()
  await settle()
  assert.equal(dialog.modal.openings, 1)
  assert.equal(dialog.tab('wow').visible, false)

  dialog.server.heldSummaries[0].respond()
  await settle()
  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], ['', true])
})

test('a summary of a closed opening is ignored by the next one', async (t) => {
  const reactions = [...users(0, 101, 'love'), { user: userId(200), type: 'wow' }]
  const dialog = await setup(t, reactions)

  dialog.server.holdSummary = true
  dialog.open()
  await settle()
  dialog.close()
  reactions.pop()
  dialog.open()
  await settle()
  const [stale, fresh] = dialog.server.heldSummaries

  fresh.respond()
  await settle()
  stale.respond()
  await settle()
  assert.equal(dialog.tab('wow').visible, false)
})

test('a type whose users are all left out of the list is not offered with a number', async (t) => {
  // Counted in the summary, but the list leaves the account out (#8772)
  const dialog = await setup(t, [
    ...users(0, 101, 'love'),
    { user: userId(200), type: 'wow', hidden: true },
  ])
  dialog.open()
  await settle()
  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], ['', true])

  dialog.switchTo('wow')
  await settle()
  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], [0, false])
  assert.equal(dialog.active(), 'all')
  assert.equal(dialog.showMore.hidden, false)
})

test('a complete list leaves out a type the summary counts only for hidden accounts', async (t) => {
  const dialog = await setup(t, [
    ...users(0, 3, 'love'),
    { user: userId(9), type: 'wow', hidden: true },
  ])
  dialog.open()
  await settle()

  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], [0, false])
  assert.equal(dialog.tab('all').count, 3)
  assert.equal(dialog.server.requests.length, 1)
})

test('an empty list after a nonzero summary shows an empty All tab', async (t) => {
  const dialog = await setup(t, [{ user: userId(9), type: 'wow', hidden: true }])
  dialog.open()
  await settle()

  assert.equal(dialog.modal.openings, 1)
  assert.deepEqual([dialog.tab('all').count, dialog.tab('all').users], [0, []])
  for (const name of ['thumbs-up', 'smile', 'love', 'wow']) {
    assert.equal(dialog.tab(name).visible, false)
  }
  assert.equal(dialog.showMore.hidden, true)
})

test('a page that answers after the dialog closed changes nothing', async (t) => {
  const dialog = await setup(t, users(0, 150, 'love'))
  dialog.open()
  await settle()

  dialog.server.hold = true
  dialog.showMore.click()
  dialog.close()
  dialog.server.held[0].respond()
  await settle()

  assert.equal(dialog.tab('all').users.length, 100)
  assert.equal(dialog.tab('all').count, '')
  assert.equal(dialog.showMore.disabled, true)
  assert.equal(dialog.errors(), 0)
})

test('a page that fails after the dialog closed shows no error', async (t) => {
  const dialog = await setup(t, users(0, 150, 'love'))
  dialog.open()
  await settle()

  dialog.server.hold = true
  dialog.server.fail = 1
  dialog.showMore.click()
  dialog.close()
  dialog.server.held[0].respond()
  await settle()

  assert.equal(dialog.errors(), 0)
  assert.equal(dialog.tab('all').users.length, 100)

  dialog.server.hold = false
  dialog.open()
  await settle()
  assert.equal(dialog.tab('all').users.length, 100)
  assert.equal(dialog.showMore.hidden, false)
  assert.equal(dialog.showMore.disabled, false)
})

test('a type tab pages with its own cursor and shows its number once complete', async (t) => {
  const dialog = await setup(t, [...users(0, 250, 'love'), ...users(250, 1, 'wow')])
  dialog.open()
  await settle()

  dialog.switchTo('love')
  await settle()
  dialog.showMore.click()
  await settle()
  assert.equal(dialog.tab('love').count, '')
  dialog.showMore.click()
  await settle()

  const loveRequests = dialog.server.requests.filter((params) => params.get('type') === 'love')
  assert.deepEqual(
    loveRequests.map((params) => params.get('cursor')),
    [null, userId(99), userId(199)],
  )
  assert.deepEqual([dialog.tab('love').count, dialog.tab('love').users.length], [250, 250])
  assert.equal(dialog.tab('all').users.length, 100)
  assert.equal(dialog.showMore.hidden, true)
})

test('focus on a reaction tab that turns out empty moves to the All tab', async (t) => {
  const dialog = await setup(t, [
    ...users(0, 101, 'love'),
    { user: userId(200), type: 'wow', hidden: true },
  ])
  dialog.open()
  await settle()

  dialog.element('wow-tab').focus()
  dialog.switchTo('wow')
  await settle()

  assert.equal(dialog.tab('wow').visible, false)
  assert.equal(dialog.active(), 'all')
  assert.equal(dialog.focused(), 'all-tab')
})

test('focus elsewhere stays put when an empty reaction tab is hidden', async (t) => {
  const dialog = await setup(t, [
    ...users(0, 101, 'love'),
    { user: userId(200), type: 'wow', hidden: true },
  ])
  dialog.open()
  await settle()

  dialog.server.hold = true
  dialog.switchTo('wow')
  dialog.element('project-like-modal').focus()
  dialog.server.held[0].respond()
  await settle()

  assert.equal(dialog.active(), 'all')
  assert.equal(dialog.focused(), 'project-like-modal')
})

test('without its summary the dialog still reaches every user through All, and reopening asks again', async (t) => {
  const dialog = await setup(t, [...users(0, 100, 'love'), ...users(100, 1, 'wow')])
  const summariesBefore = dialog.server.summaries

  dialog.server.failSummary = 1
  dialog.open()
  await settle()
  assert.equal(dialog.server.summaries, summariesBefore + 1)
  assert.equal(dialog.modal.openings, 1)
  assert.deepEqual([dialog.tab('love').count, dialog.tab('love').visible], ['', true])
  // Only the summary knows of the wow user beyond the first page
  assert.equal(dialog.tab('wow').visible, false)

  dialog.showMore.click()
  await settle()
  assert.equal(dialog.tab('all').count, 101)
  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], ['', true])

  dialog.close()
  dialog.open()
  await settle()
  assert.equal(dialog.server.summaries, summariesBefore + 2)
  assert.deepEqual([dialog.tab('wow').count, dialog.tab('wow').visible], ['', true])
})

test('clicking a reaction updates picker buttons and keeps old counts if summary refresh fails', async (t) => {
  t.mock.method(console, 'error', () => {})
  const dialog = await setup(t, [{ user: userId(0), type: 'wow' }])
  await settle()

  const counterBefore = dialog.element('project-like-counter').textContent
  const pickerBtn = dialog.element('project-like-detail').querySelector('.btn[data-like-type="4"]')
  const smallPickerBtn = dialog
    .element('project-like-detail-small')
    .querySelector('.btn[data-like-type="4"]')

  dialog.server.failSummary = 1
  pickerBtn.click()
  await settle()

  assert.equal(pickerBtn.classList.contains('active'), true)
  assert.equal(smallPickerBtn.classList.contains('active'), true)
  assert.equal(dialog.element('project-like-counter').textContent, counterBefore)
})

test('a reaction updates the counters of both layouts', async (t) => {
  const reactions = users(0, 1, 'love')
  const dialog = await setup(t, reactions)

  // The first click adds the reaction, the second one removes it
  for (const [count, picker] of [
    [2, 'project-like-detail-small'],
    [1, 'project-like-detail'],
  ]) {
    if (count === 2) reactions.push(...users(1, 1, 'wow'))
    else reactions.pop()
    dialog.element(picker).querySelector().click()
    await settle()

    assert.equal(dialog.element('project-like-counter').textContent, `${count} reactions`)
    assert.equal(dialog.element('project-like-counter-small').textContent, `${count} reactions`)
  }
})

test('a slow first load does not replace the counters of a newer reaction', async (t) => {
  const reactions = users(0, 1, 'love')
  const dialog = await setup(t, reactions, true)
  dialog.server.holdSummary = false

  reactions.push(...users(1, 1, 'wow'))
  dialog.react()
  await settle()
  dialog.server.heldSummaries[0].respond()
  await settle()

  assert.equal(dialog.element('project-like-counter').textContent, '2 reactions')
  assert.equal(dialog.element('project-like-counter-small').textContent, '2 reactions')
})
