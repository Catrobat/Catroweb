import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier.startsWith('.') && !specifier.endsWith('ProjectList.js')) {
      return {
        url: `data:text/javascript,${encodeURIComponent('export const normalizeApiResponse = (data) => data; export const shareOrCopy = () => {}; export const escapeAttr = () => ""; export const escapeHtml = () => ""; export const buildPictureHTML = () => ""; export const createPictureElement = () => ({}); export const showCustomTopBarTitle = () => {}; export const showDefaultTopBarTitle = () => {}; export const getHorizontalScrollPosition = () => ({ left: 0, right: 0, progress: 0 })')}`,
        shortCircuit: true,
      }
    }
    return next(specifier, context)
  },
})
const { ProjectList } = await import('../../assets/Project/ProjectList.js')
hooks.deregister()

test('a history event reopens only its matching list, once', (t) => {
  const previousWindow = globalThis.window
  const previousDocument = globalThis.document
  globalThis.window = Object.assign(new EventTarget(), { history: { state: null } })
  globalThis.document = { body: {} }
  t.after(() => {
    globalThis.window = previousWindow
    globalThis.document = previousDocument
  })
  t.mock.method(ProjectList.prototype, 'fetchMore', () => {})
  const opened = []
  t.mock.method(ProjectList.prototype, 'openFullView', function () {
    opened.push(this.container.id)
  })
  for (const id of ['recent', 'popular', 'featured', '']) {
    new ProjectList(
      { id, dataset: {}, querySelector: () => null, addEventListener() {} },
      'recent',
      '/api/projects',
      'views',
      'app',
    )
  }
  const navigate = (state) => window.dispatchEvent(Object.assign(new Event('popstate'), { state }))
  navigate({ type: 'ProjectList', id: 'popular', full: true })
  assert.deepEqual(opened, ['popular'])
  navigate({ type: 'ProjectList', id: 'recent', full: true })
  assert.deepEqual(opened, ['popular', 'recent'])
  for (const state of [
    null,
    { type: 'Other', id: 'popular', full: true },
    { type: 'ProjectList', id: 'popular', full: false },
    { type: 'ProjectList', id: 'missing', full: true },
    { type: 'ProjectList', id: '', full: true },
  ]) {
    navigate(state)
  }
  assert.deepEqual(opened, ['popular', 'recent'])
})
