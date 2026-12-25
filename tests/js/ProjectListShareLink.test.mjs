import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier.startsWith('.') && !specifier.endsWith('ProjectList.js')) {
      return {
        url: `data:text/javascript,${encodeURIComponent('export const normalizeApiResponse = (data) => data; export const shareOrCopy = (url) => { globalThis.copiedProjectUrl = url }; export const escapeAttr = () => ""; export const escapeHtml = () => ""; export const buildPictureHTML = () => ""; export const createPictureElement = () => ({}); export const showCustomTopBarTitle = () => {}; export const showDefaultTopBarTitle = () => {}')}`,
        shortCircuit: true,
      }
    }
    return next(specifier, context)
  },
})
const { ProjectList } = await import('../../assets/Project/ProjectList.js')
hooks.deregister()

test('profile share copies the URL the Open action actually uses', (t) => {
  t.after(() => delete globalThis.copiedProjectUrl)
  const projectUrl = 'https://share.catrobat.org/luna/project/my-game'
  const dropdown = {
    style: {},
    querySelector: () => ({ href: projectUrl }),
  }
  const events = new Map()
  const shareButton = {
    closest: () => dropdown,
    addEventListener: (name, handler) => events.set(name, handler),
  }
  const wrapper = {
    querySelector: () => null,
    querySelectorAll: (selector) => (selector === '[data-action="share"]' ? [shareButton] : []),
  }
  const list = Object.create(ProjectList.prototype)
  list.container = { dataset: {} }
  list._bindActionsForElement(wrapper)

  events.get('click')({ preventDefault() {}, stopPropagation() {} })
  assert.equal(globalThis.copiedProjectUrl, projectUrl)
  assert.equal(dropdown.style.display, 'none')
})
