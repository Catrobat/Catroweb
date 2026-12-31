import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const stubs = [
  'export const normalizeApiResponse = (data) => data',
  'export const shareOrCopy = () => {}',
  'export const getHorizontalScrollPosition = () => ({})',
  'export const escapeAttr = () => ""',
  'export const escapeHtml = () => ""',
  'export const buildPictureHTML = () => ""',
  'export const createPictureElement = () => ({})',
  'export const showCustomTopBarTitle = () => {}',
  'export const showDefaultTopBarTitle = () => {}',
  'export const showSnackbar = () => {}',
  'export const SnackbarDuration = {}',
  // sweetalert2: the deletion is always confirmed
  'export default { fire: async () => ({ isConfirmed: true }) }',
].join(';')

registerHooks({
  resolve(specifier, context, next) {
    if (
      specifier === 'sweetalert2' ||
      (specifier.startsWith('.') && !specifier.endsWith('ProjectList.js'))
    ) {
      return {
        url: `data:text/javascript,${encodeURIComponent(stubs)}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    return next(specifier, context)
  },
})
const { ProjectList } = await import('../../assets/Project/ProjectList.js')

// Deletes the only loaded card of a profile with two projects and returns the tab count.
async function countAfterDeletion(t, response) {
  let click
  const button = {
    dataset: { projectId: '1' },
    closest: () => ({ style: {} }),
    addEventListener: (_type, listener) => {
      click = listener
    },
  }
  const wrapper = {
    querySelector: () => null,
    querySelectorAll: (selector) => (selector === '[data-action="delete"]' ? [button] : []),
    remove() {},
  }
  const count = { textContent: '2' }

  const originalDocument = globalThis.document
  const originalError = console.error
  globalThis.document = { getElementById: (id) => (id === 'projects-count' ? count : null) }
  console.error = () => {}
  t.mock.method(globalThis, 'fetch', async () => response)
  t.after(() => {
    globalThis.document = originalDocument
    console.error = originalError
  })

  ProjectList.prototype._bindActionsForElement.call(
    {
      container: { dataset: {} },
      projectsContainer: { children: [] },
      projectsLoaded: 1,
      hasMoreFromApi: true,
      observeEnd() {},
    },
    wrapper,
  )
  await click({ preventDefault() {}, stopPropagation() {} })

  return String(count.textContent)
}

test('deleting a project lowers the count in the profile tab', async (t) => {
  assert.equal(await countAfterDeletion(t, new Response(null, { status: 204 })), '1')
})

test('a failed deletion leaves the count in the profile tab', async (t) => {
  assert.equal(await countAfterDeletion(t, new Response(null, { status: 500 })), '2')
})
