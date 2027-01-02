import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'
import { runInNewContext } from 'node:vm'
import { withDisabledButton } from '../../assets/Components/PendingButton.js'

const source = readFileSync(
  new URL('../../assets/Studio/StudioDetailPage.js', import.meta.url),
  'utf8',
)
const extract = (name) => source.match(new RegExp(`^function ${name}\\(.*?^\\}`, 'ms'))[0]

// Renders the Join button for a logged-in non-member and returns it with everything it touches
function setup(method = 'POST') {
  const requests = []
  const snackbars = []
  let reloads = 0
  const url = method === 'POST' ? '/api/studios/1/join' : '/api/studios/1/leave'
  const button = {
    disabled: false,
    getAttribute: (name) => (name === 'data-url' ? url : method),
    addEventListener(_type, listener) {
      this.listener = listener
    },
    // Like a browser: a disabled button gets no click events
    click() {
      if (!this.disabled) this.listener({ preventDefault() {} })
    },
  }
  const elements = {
    'header-action-button': { querySelectorAll: () => [button] },
    'studio-header': { dataset: { transError: 'Something went wrong' } },
  }

  runInNewContext(
    `${extract('renderActionButton')}
${extract('makeAjaxRequest')}
renderActionButton({ dataset: {} }, { is_public: true }, '', '1', true, false, ${method === 'DELETE'})`,
    {
      withDisabledButton,
      escapeHtml: String,
      handleStudio403() {},
      showSnackbar: (_target, message) => snackbars.push(message),
      SnackbarDuration: {},
      console: { error() {} },
      document: { getElementById: (id) => elements[id] },
      window: { location: { reload: () => reloads++ } },
      fetch: () => {
        const request = Promise.withResolvers()
        requests.push(request)
        return request.promise
      },
    },
  )

  return { button, requests, snackbars, reloads: () => reloads }
}

test('repeated clicks send one join request', () => {
  const { button, requests } = setup()

  button.click()
  button.click()

  assert.equal(requests.length, 1)
  assert.equal(button.disabled, true)
})

test('a network error shows a message and enables the button again', async () => {
  const { button, requests, snackbars } = setup()

  button.click()
  requests[0].reject(new TypeError('Failed to fetch'))
  await setImmediate()

  assert.deepEqual(snackbars, ['Something went wrong'])
  assert.equal(button.disabled, false)
})

test('an error response shows a message and enables the button again', async () => {
  const { button, requests, snackbars } = setup()

  button.click()
  requests[0].resolve({ ok: false, status: 500 })
  await setImmediate()

  assert.deepEqual(snackbars, ['Something went wrong'])
  assert.equal(button.disabled, false)
})

test('a successful request reloads the page and keeps the button disabled', async () => {
  const { button, requests, reloads } = setup()

  button.click()
  requests[0].resolve({ ok: true, status: 200 })
  await setImmediate()

  assert.equal(reloads(), 1)
  assert.equal(button.disabled, true)
})

test('a 409 from a join request reloads the page and keeps the button disabled', async () => {
  const { button, requests, snackbars, reloads } = setup('POST')

  button.click()
  requests[0].resolve({ ok: false, status: 409 })
  await setImmediate()

  assert.deepEqual(snackbars, [])
  assert.equal(reloads(), 1)
  assert.equal(button.disabled, true)
})

test('a 409 from a leave request shows a message and enables the button again', async () => {
  const { button, requests, snackbars, reloads } = setup('DELETE')

  button.click()
  requests[0].resolve({ ok: false, status: 409 })
  await setImmediate()

  assert.deepEqual(snackbars, ['Something went wrong'])
  assert.equal(reloads(), 0)
  assert.equal(button.disabled, false)
})
