import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'
import { runInNewContext } from 'node:vm'
import { withDisabledButton } from '../../assets/Components/PendingButton.js'

class EnglishAcceptLanguage {
  get() {
    return 'en'
  }
}

const read = (path) =>
  readFileSync(new URL(`../../assets/${path}`, import.meta.url), 'utf8')
    .replace(/^import .*$/gm, '')
    .replace(/^export /gm, '')

function makeButton(properties = {}) {
  const listeners = []
  return {
    disabled: false,
    dataset: {},
    style: {},
    addEventListener: (_type, listener) => listeners.push(listener),
    // Like a browser: a disabled button gets no click events
    click() {
      if (!this.disabled) for (const listener of listeners) listener({ currentTarget: this })
    },
    ...properties,
  }
}

function makeFetch() {
  const requests = []
  const fetch = (url, options = {}) => {
    const { promise, resolve, reject } = Promise.withResolvers()
    requests.push({ url, method: options.method ?? 'GET', resolve, reject })
    return promise
  }
  return { fetch, requests }
}

test('the button is disabled until the action is done, also when it fails', async () => {
  const button = makeButton()
  const first = Promise.withResolvers()
  let calls = 0
  const run = () =>
    withDisabledButton(button, () => {
      calls++
      return first.promise
    })

  const pending = run()
  await run()
  assert.equal(calls, 1)
  assert.equal(button.disabled, true)

  first.reject(new Error('Offline'))
  await assert.rejects(pending, /Offline/)
  assert.equal(button.disabled, false)
})

const makeSpinnerElement = () => ({
  style: {},
  classList: { add() {} },
  setAttribute() {},
  appendChild() {},
})

test('a pending studio join request blocks both actions even after its row is rendered again', async () => {
  const { fetch, requests } = makeFetch()
  const badge = { textContent: '1', style: {} }
  let row
  const controller = runInNewContext(
    `${read('controllers/studio/join-requests_controller.js').replace('default class', 'class JoinRequestsController')}\nnew JoinRequestsController()`,
    {
      Controller: class {},
      fetch,
      escapeHtml: String,
      escapeAttr: String,
      studioPageUrl: String,
      buildPictureHTML: () => '',
      SnackbarDuration: {},
      showSnackbar() {},
      document: {
        createElement() {
          const accept = makeButton()
          const decline = makeButton()
          return {
            accept,
            decline,
            querySelector: (selector) =>
              selector === '.join-request-accept-btn' ? accept : decline,
            querySelectorAll: () => [accept, decline],
            remove() {
              row = null
            },
          }
        },
        getElementById: (id) =>
          id === 'join-request-42' ? row : id === 'join-requests-badge' ? badge : null,
      },
    },
  )
  controller.element = { dataset: {} }
  controller.joinRequestsUrlValue = '/api/studios/1/join-requests'
  const request = { id: 42, username: 'Ada' }
  row = controller._renderJoinRequest(request)
  row.accept.click()
  row.decline.click()
  assert.equal(requests.length, 1)
  assert.match(requests[0].url, /\/42\/accept$/)
  assert.equal(row.accept.disabled, true)
  assert.equal(row.decline.disabled, true)

  row = controller._renderJoinRequest(request)
  assert.equal(row.accept.disabled, true)
  assert.equal(row.decline.disabled, true)
  row.decline.click()
  assert.equal(requests.length, 1)

  requests[0].resolve(new Response(null, { status: 500 }))
  await setImmediate()
  assert.equal(row.accept.disabled, false)
  assert.equal(row.decline.disabled, false)

  row.decline.click()
  assert.equal(requests.length, 2)
  assert.match(requests[1].url, /\/42\/decline$/)
  requests[1].resolve(new Response(null, { status: 204 }))
  await setImmediate()
  assert.equal(row, null)
  assert.equal(badge.textContent, '0')
})

test('a slow studio join request page cannot restore a row resolved while it was loading', async () => {
  const { fetch, requests } = makeFetch()
  const list = {
    children: [],
    set innerHTML(_html) {
      this.children = []
    },
    appendChild(row) {
      this.children.push(row)
    },
    querySelectorAll(selector) {
      return this.children.filter(({ className }) => className?.includes(selector.slice(1)))
    },
  }
  const controller = runInNewContext(
    `${read('controllers/studio/join-requests_controller.js').replace('default class', 'class JoinRequestsController')}\nnew JoinRequestsController()`,
    {
      Controller: class {},
      fetch,
      URL,
      window: { location: { origin: 'https://share.catrobat.org' } },
      SnackbarDuration: {},
      showSnackbar() {},
      document: {
        createElement: () => ({
          remove() {
            list.children = list.children.filter((child) => child !== this)
          },
        }),
        getElementById: (id) => (id === 'join-requests' ? list : null),
      },
    },
  )
  controller.element = { dataset: {} }
  controller.joinRequestsUrlValue = '/api/studios/1/join-requests'
  controller.listElementIdValue = 'join-requests'
  controller._renderJoinRequest = (request) => request

  const accept = controller._handleAction('42', 'accept')
  const oldLoad = controller.loadJoinRequests()
  const currentLoad = controller.loadJoinRequests()
  const body = Promise.withResolvers()
  requests[2].resolve({ ok: true, json: () => body.promise })
  requests[1].resolve(Response.json({ data: [{ id: '42' }] }))
  await oldLoad

  requests[0].resolve(new Response(null, { status: 204 }))
  await accept
  assert.equal(list.children.length, 0)
  body.resolve({ data: [{ id: '42' }, { id: '43' }], has_more: true, next_cursor: 'next' })
  await currentLoad

  assert.deepEqual(
    list.children.map(({ id }) => id),
    ['43'],
  )
  assert.equal(controller.cursor, 'next')

  const freshLoad = controller.loadJoinRequests()
  requests[3].resolve(Response.json({ data: [{ id: '42' }] }))
  await freshLoad
  assert.deepEqual(
    list.children.map(({ id }) => id),
    ['42'],
  )
})

test('a double click posts a project comment once', async () => {
  const button = makeButton()
  const message = { value: 'Nice project', addEventListener() {} }
  const comments = { dataset: { pathCommentsListUrl: '/comments' } }
  const { fetch, requests } = makeFetch()
  const context = {
    AcceptLanguage: EnglishAcceptLanguage,
    withDisabledButton,
    fetch,
    console,
    sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} },
    URLSearchParams,
    window: { location: {}, addEventListener() {} },
    document: {
      addEventListener() {},
      createElement: makeSpinnerElement,
      createElementNS: makeSpinnerElement,
      getElementById: () => null,
      getElementsByClassName: () => [],
      querySelectorAll: () => [],
      querySelector: (selector) =>
        ({
          '#comment-post-button': button,
          '#comment-message': message,
          '#comment-cancel-button': makeButton(),
          '.js-project-comments': comments,
        })[selector] ?? null,
    },
  }
  runInNewContext(`${read('Project/ProjectComments.js')}\nProjectComments({})`, context)

  button.click()
  button.click()
  const posts = () => requests.filter(({ method }) => method === 'POST')
  assert.equal(posts().length, 1)

  posts()[0].resolve(Response.json({ id: 1 }))
  await setImmediate()
  assert.equal(message.value, '')
  assert.equal(button.disabled, false)
})

async function makeFollowerPage(action, header = false) {
  let click
  const button = makeButton({ dataset: { userId: '7', userName: 'Ada' }, isConnected: true })
  const overview = {
    dataset: { userId: '1', userRole: 'user', unfollowButton: 'Unfollow %username%' },
  }
  const confirmation = Promise.withResolvers()
  const calls = []
  const buttonSelector = header ? '.profile-follows.unfollow-btn' : `.${action}-btn`
  const list = {
    after() {},
    classList: { toggle() {} },
    insertAdjacentHTML() {},
    replaceChildren() {},
    querySelectorAll: () => [],
  }
  const { fetch, requests } = makeFetch()
  runInNewContext(
    read('User/FollowerOverview.js').replaceAll("await import('sweetalert2')", 'sweetalert'),
    {
      sweetalert: {
        default: {
          fire: (options) => {
            calls.push(options)
            return confirmation.promise
          },
        },
      },
      escapeHtml: (text) => text,
      withDisabledButton,
      fetch,
      console,
      AbortController,
      URLSearchParams,
      window: { location: {} },
      document: {
        addEventListener: (_type, listener) => listener(),
        createElement: () => makeButton({ setAttribute() {}, append() {} }),
        getElementById: (id) => (id.includes('count') ? null : list),
        querySelector: (selector) =>
          ({
            '.js-follower-overview': overview,
            [header ? '.profile' : '.tab-content']: {
              addEventListener: (_type, listener) => {
                click = () =>
                  listener({
                    target: { closest: (name) => (name === buttonSelector ? button : null) },
                    preventDefault() {},
                    stopImmediatePropagation() {},
                  })
              },
            },
          })[selector] ?? null,
      },
    },
  )
  const page = () => Response.json({ data: [], total_followers: 0, total_following: 1 })
  for (const request of requests.splice(0)) request.resolve(page())
  await setImmediate()
  return { button, click, requests, page, confirmation, calls }
}

test('a follow button stays disabled until the lists are reloaded', async () => {
  const { button: followButton, click, requests, page } = await makeFollowerPage('follow')
  click()
  click()
  assert.equal(requests.length, 1)
  requests.shift().resolve(new Response(null, { status: 204 }))
  await setImmediate()
  click()
  assert.deepEqual(
    requests.map(({ method }) => method),
    ['GET', 'GET'],
  )
  assert.equal(followButton.disabled, true)

  for (const request of requests) request.resolve(page())
  await setImmediate()
  assert.equal(followButton.disabled, false)
})

test('unfollow prevents duplicate confirmations and waits for both lists to reload', async () => {
  const { button, click, requests, page, confirmation, calls } = await makeFollowerPage('unfollow')
  click()
  click()
  await setImmediate()
  assert.equal(calls.length, 1)
  assert.equal(button.disabled, true)
  confirmation.resolve({ value: true })
  await setImmediate()
  assert.equal(requests.length, 1)
  assert.equal(requests[0].method, 'DELETE')
  assert.equal(button.disabled, true)
  requests.shift().resolve(new Response(null, { status: 204 }))
  await setImmediate()
  assert.equal(requests.length, 2)
  requests.shift().resolve(page())
  await setImmediate()
  assert.equal(button.disabled, true)
  requests.shift().resolve(page())
  await setImmediate()
  assert.equal(button.disabled, false)
})

for (const header of [false, true]) {
  const location = header ? 'profile header' : 'follower list'
  test(`cancelling unfollow returns focus to the enabled button in the ${location}`, async () => {
    const { button, click, requests, confirmation, calls } = await makeFollowerPage(
      'unfollow',
      header,
    )
    let focusCalls = 0
    button.focus = () => {
      assert.equal(button.disabled, false)
      focusCalls++
    }
    click()
    click()
    await setImmediate()
    assert.equal(calls.length, 1)
    assert.equal(button.disabled, true)
    confirmation.resolve({ isDismissed: true })
    await setImmediate()
    assert.equal(requests.length, 0)
    assert.equal(button.disabled, false)
    assert.equal(focusCalls, 0)
    assert.equal(calls[0].returnFocus, false)
    calls[0].didClose()
    assert.equal(focusCalls, 1)
  })
}

test('cancelling unfollow restores focus when the dialog closes before its result settles', async () => {
  const { button, click, requests, confirmation, calls } = await makeFollowerPage('unfollow')
  let focusCalls = 0
  button.focus = () => {
    assert.equal(button.disabled, false)
    focusCalls++
  }

  click()
  await setImmediate()
  calls[0].didClose()
  assert.equal(button.disabled, true)
  assert.equal(focusCalls, 0)

  confirmation.resolve({ isDismissed: true })
  await setImmediate()
  assert.equal(requests.length, 0)
  assert.equal(button.disabled, false)
  assert.equal(focusCalls, 1)
})

test('a changed password cannot be saved again before the success message is closed', async () => {
  const saveButton = makeButton()
  const form = { reportValidity: () => true, reset() {} }
  const message = Promise.withResolvers()
  const patches = []
  runInNewContext(
    `${read('User/MyProfilePage.js')}\nnew OwnProfile('').initSaveSecuritySettings()`,
    {
      withDisabledButton,
      ApiPatchFetch: class {
        constructor(_url, _data, _name, _error, onSuccess, _messages, onDone) {
          this.run = () => patches.push({ onSuccess, onDone })
        }
      },
      MessageDialogs: { showSuccessMessage: () => message.promise },
      Modal: { getInstance: () => ({ hide() {} }) },
      myProfileConfiguration: { messages: {} },
      window: {
        FormData: class {
          get() {}
        },
      },
      document: {
        addEventListener() {},
        getElementById: (id) =>
          ({
            'security_settings-save_action': saveButton,
            'security-settings-form': form,
          })[id],
      },
    },
  )

  saveButton.click()
  saveButton.click()
  assert.equal(patches.length, 1)
  patches[0].onSuccess()
  patches[0].onDone()
  await setImmediate()
  assert.equal(saveButton.disabled, true)

  message.resolve()
  await setImmediate()
  assert.equal(saveButton.disabled, false)

  saveButton.click()
  patches[1].onDone()
  await setImmediate()
  assert.equal(saveButton.disabled, false)
})

test('a pending studio invite submission ignores repeated form submits and allows retry on error', async () => {
  const { fetch, requests } = makeFetch()
  const button = makeButton()
  const error = { style: {}, textContent: '' }
  let submit
  const form = {
    dataset: { transError: 'Try again' },
    querySelector: () => ({ value: 'invite-code' }),
    addEventListener: (_type, listener) => {
      submit = listener
    },
  }
  const elements = {
    'studio-join-with-code-form': form,
    'studio-join-with-code-error': error,
    'studio-join-with-code-submit': button,
    'js-api-routing': { dataset: { baseUrl: '' } },
  }
  runInNewContext(read('Studio/JoinWithCodePage.js'), {
    document: { getElementById: (id) => elements[id] },
    fetch,
    AcceptLanguage: class {
      get() {
        return 'en'
      }
    },
  })

  const event = { preventDefault() {} }
  const pending = submit(event)
  await submit(event)
  assert.equal(requests.length, 1)
  assert.equal(button.disabled, true)

  requests[0].resolve(new Response(null, { status: 500 }))
  await pending
  assert.equal(error.textContent, 'Try again')
  assert.equal(button.disabled, false)

  const retry = submit(event)
  assert.equal(requests.length, 2)
  requests[1].resolve(new Response(null, { status: 500 }))
  await retry
})

async function assertSingleCommentAfterConcurrentLoad(listFinishesFirst) {
  const button = makeButton()
  const message = { value: 'Hi', addEventListener() {} }
  const comments = { dataset: { pathCommentsListUrl: '/comments', currentUserId: '1' } }
  const wrapperChildren = []
  const commentsWrapper = {
    prepend(el) {
      wrapperChildren.unshift(el)
    },
    appendChild(node) {
      wrapperChildren.push(...(node.children ?? [node]))
    },
  }
  const makeNode = (tag) => {
    const el = makeSpinnerElement(tag)
    el.dataset = {}
    el.classList = { add() {}, remove() {}, contains: () => false }
    el.style = {}
    el.children = []
    el.setAttribute = () => {}
    el.addEventListener = () => {}
    el.querySelector = () => null
    el.querySelectorAll = () => []
    el.replaceChildren = () => {}
    el.appendChild = (child) => {
      el.children.push(child)
      return child
    }
    el.cloneNode = () => makeNode(tag)
    return el
  }
  const { fetch, requests } = makeFetch()
  const context = {
    AcceptLanguage: EnglishAcceptLanguage,
    withDisabledButton,
    fetch,
    console,
    createPictureElement: () => makeNode('picture'),
    getPageLocales: () => ['en'],
    sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} },
    URLSearchParams,
    window: { location: {}, addEventListener() {} },
    document: {
      addEventListener() {},
      createDocumentFragment: () => ({
        children: [],
        appendChild(el) {
          this.children.push(el)
        },
      }),
      createElement: makeNode,
      createElementNS: makeNode,
      getElementById: (id) => wrapperChildren.find((el) => el.id === id) ?? null,
      getElementsByClassName: () => [],
      querySelectorAll: () => [],
      querySelector: (selector) =>
        ({
          '#comment-post-button': button,
          '#comment-message': message,
          '#comment-cancel-button': makeButton(),
          '#comments-wrapper': commentsWrapper,
          '.js-project-comments': comments,
        })[selector] ?? null,
    },
  }
  runInNewContext(`${read('Project/ProjectComments.js')}\nProjectComments({})`, context)

  button.click()
  const postRequest = requests.find(({ method }) => method === 'POST')
  const listRequest = requests.find(({ method }) => method === 'GET')

  const postedComment = {
    id: 'c-1',
    message: 'Hi',
    created_at: '2026-12-30T00:00:00Z',
    user: { id: '1', username: 'ada' },
  }
  const finishPost = () => postRequest.resolve(Response.json(postedComment))
  const finishList = () =>
    listRequest.resolve(
      Response.json({
        data: [
          postedComment,
          {
            id: 'c-2',
            message: 'Older',
            created_at: '2026-12-29T00:00:00Z',
            user: { id: '2', username: 'grace' },
          },
        ],
        has_more: false,
      }),
    )

  for (const finish of listFinishesFirst ? [finishList, finishPost] : [finishPost, finishList]) {
    finish()
    await setImmediate()
  }

  assert.deepEqual(
    wrapperChildren.map((el) => el.id),
    ['comment-c-1', 'comment-c-2'],
  )
  assert.equal(message.value, '')
}

test('a posted comment appears once when the first list page arrives last', () =>
  assertSingleCommentAfterConcurrentLoad(false))

test('a posted comment appears once when the first list page arrives first', () =>
  assertSingleCommentAfterConcurrentLoad(true))
