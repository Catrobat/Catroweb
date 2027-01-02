import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'
import { runInNewContext } from 'node:vm'

import { withDisabledButton } from '../../assets/Components/PendingButton.js'

const source = readFileSync(
  new URL('../../assets/Project/ProjectComments.js', import.meta.url),
  'utf8',
)
  .replace(/^import .*\r?\n/gm, '')
  .replace('export function', 'function')
  .replaceAll("import('sweetalert2')", 'Promise.resolve({ default: mockSwal })')

function setup(responses) {
  const requests = []
  const popUps = []
  const windowListeners = {}
  const rafQueue = []
  const retryListeners = {}

  const commentsWrapper = {
    appendChild() {},
  }
  const retryWrapper = {
    hidden: true,
  }
  const retryButton = {
    disabled: false,
    addEventListener(type, listener) {
      retryListeners[type] = listener
    },
  }
  const elements = {
    '.js-project-comments': {
      dataset: {
        projectId: '1',
        pathCommentsListUrl: '/api/projects/1/comments',
        pathCommentsBaseUrl: '/api/projects/1/comments',
      },
    },
    '#comments-wrapper': commentsWrapper,
    '#comments-retry-wrapper': retryWrapper,
    '#comments-retry-button': retryButton,
  }

  runInNewContext(`${source}\nProjectComments({ defaultErrorMessage: 'Load failed' })`, {
    AcceptLanguage: class {
      get() {
        return 'en'
      }
    },
    mockSwal: {
      fire(options) {
        popUps.push(options)
        return Promise.resolve({})
      },
    },
    URLSearchParams,
    window: {
      scrollY: 800,
      innerHeight: 1000,
      addEventListener(type, listener) {
        windowListeners[type] = listener
      },
    },
    requestAnimationFrame(callback) {
      rafQueue.push(callback)
    },
    document: {
      documentElement: { scrollHeight: 2000 },
      addEventListener() {},
      querySelector: (selector) => elements[selector] ?? null,
      querySelectorAll: () => [],
      getElementsByClassName: () => [],
      getElementById: () => null,
      createDocumentFragment: () => ({ appendChild() {} }),
      createElement: () => ({ appendChild() {}, setAttribute() {} }),
      createElementNS: () => ({ setAttribute() {}, appendChild() {} }),
    },
    sessionStorage: {
      getItem: () => null,
      setItem() {},
      removeItem() {},
    },
    withDisabledButton,
    fetch(url) {
      requests.push(url)
      const next = responses.shift()
      if (next instanceof Error) {
        return Promise.reject(next)
      }
      return Promise.resolve(next)
    },
  })

  function scroll() {
    windowListeners.scroll?.()
    while (rafQueue.length > 0) {
      rafQueue.shift()()
    }
  }

  function clickRetry() {
    if (!retryButton.disabled) {
      return retryListeners.click?.()
    }
    return undefined
  }

  return { requests, popUps, retryWrapper, retryButton, scroll, clickRetry }
}

test('stops retrying on scroll after an HTTP error response', async () => {
  const { requests, popUps, retryWrapper, scroll } = setup([
    { ok: true, json: async () => ({ data: [], has_more: true, next_cursor: 'c1' }) },
    { ok: false, status: 500 },
  ])
  await setImmediate()

  assert.equal(requests.length, 1)
  assert.equal(retryWrapper.hidden, true)
  scroll()
  await setImmediate()

  assert.equal(requests.length, 2)
  assert.equal(popUps.length, 1)
  assert.equal(popUps[0].title, 'Load failed')
  assert.equal(retryWrapper.hidden, false)

  scroll()
  scroll()
  await setImmediate()

  assert.equal(requests.length, 2)
  assert.equal(popUps.length, 1)
})

test('stops retrying on scroll after a network error on initial load', async () => {
  const { requests, popUps, retryWrapper, scroll } = setup([new TypeError('Failed to fetch')])
  await setImmediate()

  assert.equal(requests.length, 1)
  assert.equal(popUps.length, 1)
  assert.equal(retryWrapper.hidden, false)

  scroll()
  scroll()
  await setImmediate()

  assert.equal(requests.length, 1)
  assert.equal(popUps.length, 1)
})

test('clicking retry reloads with the retained cursor and restores scroll loading', async () => {
  const { requests, popUps, retryWrapper, retryButton, scroll, clickRetry } = setup([
    { ok: true, json: async () => ({ data: [], has_more: true, next_cursor: 'c1' }) },
    { ok: false, status: 500 },
    { ok: true, json: async () => ({ data: [], has_more: true, next_cursor: 'c2' }) },
    { ok: true, json: async () => ({ data: [], has_more: false, next_cursor: null }) },
  ])
  await setImmediate()

  scroll()
  await setImmediate()
  assert.equal(requests[1], '/api/projects/1/comments?limit=20&cursor=c1')
  assert.equal(retryWrapper.hidden, false)

  scroll()
  await setImmediate()
  assert.equal(requests.length, 2)

  await clickRetry()
  assert.equal(requests[2], '/api/projects/1/comments?limit=20&cursor=c1')
  assert.equal(retryWrapper.hidden, true)
  assert.equal(retryButton.disabled, false)

  scroll()
  await setImmediate()
  assert.equal(requests[3], '/api/projects/1/comments?limit=20&cursor=c2')
  assert.equal(requests.length, 4)
  assert.equal(popUps.length, 1)
})

test('a failed retry keeps scroll blocked and leaves retry available', async () => {
  const { requests, popUps, retryWrapper, retryButton, scroll, clickRetry } = setup([
    new TypeError('Failed to fetch'),
    { ok: false, status: 500 },
  ])
  await setImmediate()

  assert.equal(retryWrapper.hidden, false)
  await clickRetry()

  assert.equal(requests.length, 2)
  assert.equal(popUps.length, 2)
  assert.equal(retryWrapper.hidden, false)
  assert.equal(retryButton.disabled, false)

  scroll()
  await setImmediate()
  assert.equal(requests.length, 2)
})

test('keeps loading further pages on scroll while requests succeed', async () => {
  const { requests, popUps, scroll } = setup([
    { ok: true, json: async () => ({ data: [], has_more: true, next_cursor: 'c1' }) },
    { ok: true, json: async () => ({ data: [], has_more: true, next_cursor: 'c2' }) },
    { ok: true, json: async () => ({ data: [], has_more: false, next_cursor: null }) },
  ])
  await setImmediate()

  scroll()
  await setImmediate()
  scroll()
  await setImmediate()

  assert.equal(requests.length, 3)
  assert.equal(popUps.length, 0)
})
