import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const snackbars = []

const modules = new Map([
  ['@hotwired/stimulus', 'export class Controller {}'],
  ['../../Api/AcceptLanguage', 'export default class { get() { return "en" } }'],
  ['../../Api/ResponseHelper', 'export function extractFieldErrors() { return {} }'],
  [
    '../../Components/HtmlEscape',
    'export const escapeHtml = (s) => String(s); export const escapeAttr = (s) => String(s);',
  ],
  ['../../Components/PageLocale', 'export function getPageLocales() { return ["en"] }'],
  [
    '../../Components/PendingButton',
    'export function withDisabledButton(_btn, fn) { return fn() }',
  ],
  ['../../Layout/ImageVariants', 'export function buildPictureHTML() { return "" }'],
  [
    '../../Layout/Snackbar',
    'export const SnackbarDuration = { error: 5000 }; export function showSnackbar(...args) { globalThis.__commentSnackbars.push(args); }',
  ],
])

globalThis.__commentSnackbars = snackbars

const hooks = registerHooks({
  resolve(specifier, context, next) {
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

const { default: CommentController } = await import(
  '../../assets/controllers/studio/comment_controller.js'
)
hooks.deregister()

function setupController(t, transLoadError) {
  snackbars.length = 0
  const loadMoreButton = { disabled: false }
  const loadMoreTarget = {
    style: {},
    querySelector: (selector) => (selector === 'button' ? loadMoreButton : null),
  }

  globalThis.window = { location: { origin: 'https://share.catrobat.org' } }
  t.mock.method(console, 'error', () => {})
  t.after(() => {
    delete globalThis.window
    delete globalThis.fetch
  })

  const controller = new CommentController()
  controller.commentsUrlValue = '/api/studios/1/comments'
  controller.element = {
    dataset: transLoadError === undefined ? {} : { transLoadError },
  }
  controller.hasNoCommentsTarget = false
  controller.hasLoadMoreTarget = true
  controller.loadMoreTarget = loadMoreTarget

  return { controller, loadMoreButton }
}

test('loadComments shows error snackbar and resets state on non-ok response', async (t) => {
  const { controller, loadMoreButton } = setupController(t, 'Could not load comments.')
  globalThis.fetch = async () => ({
    ok: false,
    status: 500,
    json: async () => ({ data: [], has_more: false, next_cursor: null }),
  })

  await controller.loadComments()

  assert.equal(controller.loading, false)
  assert.equal(loadMoreButton.disabled, false)
  assert.deepEqual(snackbars, [['#share-snackbar', 'Could not load comments.', 5000]])
})

test('loadComments shows error snackbar and resets state on network failure', async (t) => {
  const { controller, loadMoreButton } = setupController(t)
  controller.hasMore = true
  globalThis.fetch = async () => {
    throw new Error('Network down')
  }

  await controller.loadComments()

  assert.equal(controller.loading, false)
  assert.equal(loadMoreButton.disabled, false)
  assert.deepEqual(snackbars, [
    ['#share-snackbar', 'Something went wrong. Please try again.', 5000],
  ])
})

test('sendComment increments #comments-count outside controller scope', async (t) => {
  const countEl = { textContent: '0' }
  const created = []
  globalThis.document = {
    createElement: () => ({ dataset: {}, innerHTML: '' }),
    getElementById: (id) => (id === 'comments-count' ? countEl : null),
  }
  globalThis.fetch = async () => ({
    ok: true,
    status: 201,
    json: async () => ({ id: '10', username: 'StudioUser', message: 'Hello studio!' }),
  })
  t.after(() => {
    delete globalThis.document
    delete globalThis.fetch
  })

  const controller = new CommentController()
  controller.postUrlValue = '/api/studios/1/comments'
  controller.userRoleValue = 'member'
  controller.userNameValue = 'StudioUser'
  controller.isLoggedInValue = true
  controller.element = { dataset: {} }
  controller.hasMessageInputTarget = true
  controller.messageInputTarget = { value: 'Hello studio!', style: {} }
  controller.hasCommentButtonsTarget = true
  controller.commentButtonsTarget = { style: {} }
  controller.hasNoCommentsTarget = true
  controller.noCommentsTarget = { style: { display: 'block' } }
  controller.containerTarget = {
    prepend: (el) => created.unshift(el),
  }

  await controller.sendComment()

  assert.equal(created.length, 1)
  assert.equal(countEl.textContent, '1')
  assert.equal(controller.noCommentsTarget.style.display, 'none')
})

test('deleteComment decrements #comments-count, clamps at 0, and keeps noComments hidden', async (t) => {
  const countEl = { textContent: '1' }
  const textWrapper = { innerHTML: '' }
  const commentEl = {
    dataset: {},
    querySelector: (selector) => (selector === '.comment-text' ? textWrapper : null),
    classList: { add() {} },
  }
  globalThis.document = {
    getElementById: (id) => (id === 'comments-count' ? countEl : null),
  }
  globalThis.CSS = { escape: (s) => s }
  globalThis.fetch = async () => ({ ok: true, status: 204 })
  t.after(() => {
    delete globalThis.document
    delete globalThis.CSS
    delete globalThis.fetch
  })

  const controller = new CommentController()
  controller.deleteUrlValue = '/api/studios/1/comments/__COMMENT_ID__'
  controller.element = { dataset: {} }
  controller.containerTarget = { querySelector: () => commentEl }
  controller.hasNoCommentsTarget = true
  controller.noCommentsTarget = { style: { display: 'none' } }

  await controller.deleteComment('10')

  assert.equal(countEl.textContent, '0')
  assert.equal(controller.noCommentsTarget.style.display, 'none')

  await controller.deleteComment('11')

  assert.equal(countEl.textContent, '0')
  assert.equal(controller.noCommentsTarget.style.display, 'none')
})

test('deleteComment decrements #comments-count for a comment but not for a reply', async (t) => {
  const countEl = { textContent: '1' }
  let captured = null
  globalThis.document = {
    createElement: () => ({
      dataset: {},
      innerHTML: '',
      querySelector: () => null,
      classList: { add() {} },
    }),
    getElementById: (id) => (id === 'comments-count' ? countEl : null),
  }
  globalThis.CSS = { escape: (s) => s }
  globalThis.fetch = async () => ({ ok: true, status: 204 })
  t.after(() => {
    delete globalThis.document
    delete globalThis.CSS
    delete globalThis.fetch
  })

  const controller = new CommentController()
  controller.deleteUrlValue = '/api/studios/1/comments/__COMMENT_ID__'
  controller.element = { dataset: {} }
  controller.containerTarget = {
    appendChild: (el) => {
      captured = el
    },
    querySelector: () => captured,
  }

  controller.renderComment({
    id: '11',
    parent_id: '10',
    username: 'StudioUser',
    message: 'A reply',
  })

  await controller.deleteComment('11')

  assert.equal(countEl.textContent, '1')

  controller.renderComment({ id: '10', username: 'StudioUser', message: 'A comment' })

  await controller.deleteComment('10')

  assert.equal(countEl.textContent, '0')
})

test('updateCount loads the count from the server when the header did not load', async (t) => {
  const countEl = { textContent: '' }
  const urls = []
  globalThis.document = { getElementById: () => countEl }
  globalThis.fetch = async (url) => {
    urls.push(url)
    return { ok: true, json: async () => ({ comments_count: 6 }) }
  }
  t.after(() => {
    delete globalThis.document
    delete globalThis.fetch
  })

  const controller = new CommentController()
  controller.commentsUrlValue = '/api/studios/1/comments'

  await controller.updateCount(1)

  assert.deepEqual(urls, ['/api/studios/1'])
  assert.equal(countEl.textContent, '6')
})

test('updateCount keeps #comments-count empty when the server count fails to load', async (t) => {
  const countEl = { textContent: '' }
  let response = async () => ({ ok: false })
  globalThis.document = { getElementById: () => countEl }
  globalThis.fetch = () => response()
  t.mock.method(console, 'error', () => {})
  t.after(() => {
    delete globalThis.document
    delete globalThis.fetch
  })

  const controller = new CommentController()
  controller.commentsUrlValue = '/api/studios/1/comments'

  await controller.updateCount(1)
  assert.equal(countEl.textContent, '')

  response = async () => {
    throw new Error('network')
  }
  await controller.updateCount(1)
  assert.equal(countEl.textContent, '')
})

test('updateCount ignores a server count that arrives after a newer change', async (t) => {
  const countEl = { textContent: '' }
  const answers = []
  globalThis.document = { getElementById: () => countEl }
  globalThis.fetch = () =>
    new Promise((resolve) => {
      answers.push((count) => resolve({ ok: true, json: async () => ({ comments_count: count }) }))
    })
  t.after(() => {
    delete globalThis.document
    delete globalThis.fetch
  })

  const controller = new CommentController()
  controller.commentsUrlValue = '/api/studios/1/comments'

  const first = controller.updateCount(-1)
  const second = controller.updateCount(-1)
  const third = controller.updateCount(-1)

  answers[1](3)
  await second
  assert.equal(countEl.textContent, '')

  answers[2](2)
  await third
  assert.equal(countEl.textContent, '2')

  await controller.updateCount(-1)
  answers[0](4)
  await first
  assert.equal(countEl.textContent, '1')
})
