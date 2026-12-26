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

test('malformed responses release the fetch lock for another attempt', async (t) => {
  const originalFetch = globalThis.fetch
  const originalError = console.error
  const responses = [{ data: {} }, { data: [], has_more: false }]
  let calls = 0
  globalThis.fetch = async () => ({ ok: true, json: async () => responses[calls++] })
  console.error = () => {}
  t.after(() => {
    globalThis.fetch = originalFetch
    console.error = originalError
  })

  const list = Object.create(ProjectList.prototype)
  list.empty = false
  list.fetchActive = false
  list.hasMoreFromApi = true
  list.apiUrl = '/api/projects?'
  list.projectFetchCount = 20
  list.extraHeaders = {}
  list.category = 'recent'
  list.container = { classList: { remove() {} } }
  list.projectsContainer = { appendChild() {}, innerHTML: '' }
  list.updateChevronVisibility = () => {}
  list.observeEnd = () => {}
  list.projectsLoaded = 1

  list.fetchMore()
  await new Promise(setImmediate)
  assert.equal(list.fetchActive, false)
  list.fetchMore()
  await new Promise(setImmediate)
  assert.equal(calls, 2)
  assert.equal(list.fetchActive, false)
})
