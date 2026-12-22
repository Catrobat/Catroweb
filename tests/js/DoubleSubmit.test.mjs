import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'
import { runInNewContext } from 'node:vm'
import { withDisabledButton } from '../../assets/Components/PendingButton.js'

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
      if (!this.disabled) for (const listener of listeners) listener()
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

test('a double click posts a project comment once', async () => {
  const button = makeButton()
  const message = { value: 'Nice project', addEventListener() {} }
  const comments = { dataset: { pathCommentsListUrl: '/comments' } }
  const { fetch, requests } = makeFetch()
  const context = {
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

test('a follow button stays disabled until the lists are reloaded', async () => {
  let click
  const followButton = makeButton({ dataset: { userId: '7' } })
  const overview = { dataset: { userId: '1', userRole: 'user' } }
  const list = {
    after() {},
    classList: { toggle() {} },
    insertAdjacentHTML() {},
    replaceChildren() {},
    querySelectorAll: () => [],
  }
  const { fetch, requests } = makeFetch()
  runInNewContext(read('User/FollowerOverview.js'), {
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
          '.tab-content': {
            addEventListener: (_type, listener) => {
              click = () =>
                listener({
                  target: { closest: (name) => (name === '.follow-btn' ? followButton : null) },
                  preventDefault() {},
                  stopImmediatePropagation() {},
                })
            },
          },
        })[selector] ?? null,
    },
  })
  const page = () => Response.json({ data: [], total_followers: 0, total_following: 1 })
  for (const request of requests.splice(0)) request.resolve(page())
  await setImmediate()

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
