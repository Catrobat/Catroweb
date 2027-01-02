import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const swalCalls = []

const modules = new Map([
  ['../Components/PageLocale', 'export function getPageLocales() { return ["en"] }'],
  ['../Components/PendingButton', 'export function withDisabledButton(_btn, fn) { return fn() }'],
  ['../Layout/ImageVariants', 'export function createPictureElement() { return {} }'],
  ['../Security/AccountStateErrorHandler', 'export function handleAccountState403() {}'],
  [
    'sweetalert2',
    'export default { fire: (opts) => { globalThis.__projectCommentSwal.push(opts); return Promise.resolve({}) } }',
  ],
])

globalThis.__projectCommentSwal = swalCalls

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (modules.has(specifier)) {
      return {
        url: `data:text/javascript,${encodeURIComponent(modules.get(specifier))}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    if (specifier.startsWith('.') && !specifier.endsWith('.js')) {
      return next(`${specifier}.js`, context)
    }
    return next(specifier, context)
  },
})

test('ProjectComments sends Accept-Language and shows 422 message as popup text', async (t) => {
  const prevDocument = globalThis.document
  const prevFetch = globalThis.fetch
  const prevWindow = globalThis.window
  const prevSessionStorage = globalThis.sessionStorage

  let clickHandler = null
  let capturedHeaders = null

  const postButton = {
    addEventListener(type, fn) {
      if (type === 'click') clickHandler = fn
    },
  }
  const projectComments = {
    dataset: { pathCommentsListUrl: '/api/projects/1/comments' },
    querySelectorAll: () => [],
    getElementsByClassName: () => [],
    addEventListener() {},
    createElement: () => ({
      style: {},
      classList: { add() {}, remove() {} },
      setAttribute() {},
      appendChild() {},
    }),
    createElementNS: () => ({
      style: {},
      classList: { add() {}, remove() {} },
      setAttribute() {},
      appendChild() {},
    }),
  }

  globalThis.document = {
    getElementById: (id) => (id === 'app-language' ? { dataset: { appLanguage: 'de-AT' } } : null),
    querySelector: (selector) => {
      if (selector === '#comment-post-button') return postButton
      if (selector === '.js-project-comments') return projectComments
      if (selector === '#comment-message') return { value: 'bad comment', addEventListener() {} }
      return null
    },
    querySelectorAll: () => [],
    getElementsByClassName: () => [],
    addEventListener() {},
    createElement: () => ({
      style: {},
      classList: { add() {}, remove() {} },
      setAttribute() {},
      appendChild() {},
    }),
    createElementNS: () => ({
      style: {},
      classList: { add() {}, remove() {} },
      setAttribute() {},
      appendChild() {},
    }),
  }
  globalThis.window = { location: { href: 'http://localhost/' }, addEventListener() {} }
  globalThis.sessionStorage = { getItem: () => null, setItem() {}, removeItem() {} }
  globalThis.fetch = async (_url, options) => {
    capturedHeaders = options.headers
    return {
      ok: false,
      status: 422,
      json: async () => ({
        error: {
          message: 'Validation failed',
          details: [{ field: 'message', message: 'Kommentar enthält unzulässige Wörter.' }],
        },
      }),
    }
  }

  t.after(() => {
    hooks.deregister()
    globalThis.document = prevDocument
    globalThis.fetch = prevFetch
    globalThis.window = prevWindow
    globalThis.sessionStorage = prevSessionStorage
    swalCalls.length = 0
  })

  const { ProjectComments } = await import('../../assets/Project/ProjectComments.js')
  ProjectComments({
    defaultErrorMessage: 'Could not post comment.',
  })

  await clickHandler()
  await new Promise((resolve) => setImmediate(resolve))

  assert.equal(capturedHeaders['Accept-Language'], 'de-AT')
  assert.equal(swalCalls.length, 1)
  assert.equal(swalCalls[0].title, undefined)
  assert.equal(swalCalls[0].text, 'Kommentar enthält unzulässige Wörter.')
  assert.equal(swalCalls[0].icon, 'error')
})
