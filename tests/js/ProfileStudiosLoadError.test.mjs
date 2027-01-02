import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'

// Resolve extensionless imports as Vite does, without styles or snackbar dependencies.
registerHooks({
  resolve(specifier, context, next) {
    if (specifier.endsWith('.css')) {
      return { url: 'data:text/javascript,', format: 'module', shortCircuit: true }
    }
    if (specifier === '../Layout/Snackbar') {
      return {
        url: 'data:text/javascript,export const SnackbarDuration = {}; export function showSnackbar() {}',
        format: 'module',
        shortCircuit: true,
      }
    }
    const path = /^\.\.?\//.test(specifier) && !/\.m?js$/.test(specifier) ? '.js' : ''
    const resolved = next(specifier + path, context)
    return resolved.url.includes('/assets/') ? { ...resolved, format: 'module' } : resolved
  },
})

async function setup(t, responses) {
  t.mock.method(console, 'error', () => {})
  const classes = new Set(['d-none'])
  const button = {
    hidden: true,
    disabled: false,
    setAttribute() {},
    addEventListener: (_type, listener) => {
      button.click = listener
    },
  }
  const elements = {
    '.js-profile-studios': {
      dataset: { userId: '1', transSomethingWentWrong: 'Error', transTryAgain: 'Retry' },
    },
    'studios-count': { textContent: '-' },
    'studio-cards': {
      innerHTML: '',
      after() {},
      addEventListener() {},
      insertAdjacentHTML(_position, content) {
        this.innerHTML += content
      },
    },
    'no-studios': {
      textContent: 'No studios yet',
      classList: { add: (name) => classes.add(name), remove: (name) => classes.delete(name) },
    },
  }
  let ready
  globalThis.document = {
    addEventListener: (type, listener) => {
      if (type === 'DOMContentLoaded') ready = listener
    },
    createElement: (tag) => (tag === 'button' ? button : { append() {} }),
    getElementById: (id) => elements[id] ?? null,
    querySelector: (selector) => elements[selector] ?? null,
  }
  const requests = []
  globalThis.fetch = async (url) => {
    requests.push(url)
    const response = responses.shift()
    if (response instanceof Error) throw response
    return response
  }
  await import(`../../assets/User/ProfileStudios.js?test=${encodeURIComponent(t.name)}`)
  ready()
  await setImmediate()
  return { elements, button, requests, classes }
}

const page = (data, next = null, total = data.length) =>
  Response.json({ data, total, has_more: next !== null, next_cursor: next })

test('a failed load shows an error and allows retrying the first page', async (t) => {
  const { elements, button, requests, classes } = await setup(t, [
    new Response(null, { status: 500 }),
    page([{ id: 'one', name: 'First studio' }], 'next', 2),
    page([{ id: 'two', name: 'Second studio' }], null, 2),
  ])
  assert.equal(elements['studios-count'].textContent, '-')
  assert.equal(elements['no-studios'].textContent, 'Error')
  assert.equal(button.hidden, false)
  assert.equal(button.textContent, 'Retry')
  button.click()
  button.click()
  await setImmediate()
  assert.deepEqual(requests, ['/api/users/1/studios', '/api/users/1/studios'])
  assert.equal(elements['studios-count'].textContent, 2)
  assert.match(elements['studio-cards'].innerHTML, /First studio/)
  assert.ok(classes.has('d-none'))
  assert.equal(button.textContent, 'Load More')
  assert.equal(button.hidden, false)
  button.click()
  await setImmediate()
  assert.equal(requests.at(-1), '/api/users/1/studios?cursor=next')
  assert.match(elements['studio-cards'].innerHTML, /First studio/)
  assert.match(elements['studio-cards'].innerHTML, /Second studio/)
  assert.equal(button.hidden, true)
})

test('a repeated failure can be retried and an empty response restores the empty message', async (t) => {
  const { elements, button, classes, requests } = await setup(t, [
    new Error('Offline'),
    new Response(null, { status: 503 }),
    page([]),
  ])
  assert.equal(button.textContent, 'Retry')
  button.click()
  await setImmediate()
  assert.equal(button.hidden, false)
  assert.equal(button.disabled, false)
  assert.equal(elements['no-studios'].textContent, 'Error')
  button.click()
  await setImmediate()
  assert.equal(requests.length, 3)
  assert.equal(elements['studios-count'].textContent, 0)
  assert.equal(elements['no-studios'].textContent, 'No studios yet')
  assert.ok(classes.has('d-block'))
  assert.equal(button.hidden, true)
})

test('retrying a failed later page retains previous cards and repeats the cursor', async (t) => {
  const { elements, button, requests } = await setup(t, [
    page([{ id: 'one', name: 'First studio' }], 'next', 2),
    new Error('Offline'),
    page([{ id: 'two', name: 'Second studio' }], null, 2),
  ])
  button.click()
  await setImmediate()
  assert.equal(button.textContent, 'Retry')
  assert.match(elements['studio-cards'].innerHTML, /First studio/)
  assert.equal(elements['studios-count'].textContent, 2)
  button.click()
  await setImmediate()
  assert.deepEqual(requests, [
    '/api/users/1/studios',
    '/api/users/1/studios?cursor=next',
    '/api/users/1/studios?cursor=next',
  ])
  assert.match(elements['studio-cards'].innerHTML, /First studio/)
  assert.match(elements['studio-cards'].innerHTML, /Second studio/)
  assert.equal(button.hidden, true)
})
