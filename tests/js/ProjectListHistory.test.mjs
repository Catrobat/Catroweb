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

for (const state of [
  { type: 'ProjectList', id: 'popular', full: true },
  { type: 'ProjectList', id: 'recent', full: true },
  null,
]) {
  test(`an open list handles history state ${JSON.stringify(state)}`, (t) => {
    const list = Object.create(ProjectList.prototype)
    list.container = { id: 'popular' }
    list.isFullView = true
    const open = t.mock.method(list, 'openFullView', () => {})
    const close = t.mock.method(list, 'closeFullView', () => {})
    list.handlePopState({ state })
    assert.equal(open.mock.callCount(), 0)
    assert.equal(close.mock.callCount(), state?.id === 'popular' ? 0 : 1)
  })
}

test('returning from search keeps the full list open through its registered listeners', (t) => {
  const previousWindow = globalThis.window
  globalThis.window = new EventTarget()
  t.after(() => {
    globalThis.window = previousWindow
  })
  const classes = () => ({ add() {}, remove() {} })
  const list = Object.create(ProjectList.prototype)
  Object.assign(list, {
    container: {
      id: 'popular',
      classList: classes(),
      addEventListener() {},
      clientHeight: 100,
      scrollHeight: 1000,
      scrollTop: 0,
    },
    $title: {
      querySelector: () => ({ textContent: 'Popular' }),
      style: { removeProperty() {} },
      addEventListener() {},
    },
    $body: { classList: classes() },
    isFullView: false,
  })
  // Match the old constructor too, so the regression exercises its extra listener.
  list.popStateHandler = list.closeFullView.bind(list)
  list.initListeners()
  list.openFullView()
  window.dispatchEvent(
    Object.assign(new Event('popstate'), {
      state: { type: 'ProjectList', id: 'popular', full: true },
    }),
  )
  assert.equal(list.isFullView, true)
  window.dispatchEvent(Object.assign(new Event('popstate'), { state: null }))
  assert.equal(list.isFullView, false)
})
