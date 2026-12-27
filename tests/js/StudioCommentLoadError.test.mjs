import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const snackbars = []

const modules = new Map([
  ['@hotwired/stimulus', 'export class Controller {}'],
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
