import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const modules = new Map([
  ['bootstrap', 'export class Modal {}; export class Tab {};'],
  ['../Api/ApiHelper', 'export function ApiDeleteFetch() {}; export function ApiFetch() {};'],
  ['@material/web/iconbutton/icon-button.js', ''],
  ['@material/web/menu/menu-item.js', ''],
  ['@material/web/menu/menu.js', ''],
  ['../Api/ProjectApi', 'export default class ProjectApi {}'],
  [
    '../Components/HtmlEscape',
    'export const escapeHtml = (s) => String(s); export const escapeAttr = (s) => String(s);',
  ],
  ['../Components/RedirectButton', 'export function redirect() {}'],
  [
    '../Layout/Snackbar',
    'export const SnackbarDuration = { error: 5000 }; export function showSnackbar() {}',
  ],
])

globalThis.document = {
  addEventListener() {},
  querySelector() {
    return null
  },
}

registerHooks({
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

const { submitCustomSlug } = await import('../../assets/Project/Project.js')

test('submitCustomSlug shows validation message and returns false on network failure', async () => {
  const validationMessages = []
  const Swal = {
    showValidationMessage(msg) {
      validationMessages.push(msg)
    },
  }
  globalThis.fetch = async () => {
    throw new Error('Network error')
  }

  const result = await submitCustomSlug('/api', 'proj-1', ' My-Slug ', 'Save failed', Swal)

  assert.equal(result, false)
  assert.deepEqual(validationMessages, ['Save failed'])
})

test('submitCustomSlug returns normalized slug on ok response', async () => {
  const validationMessages = []
  const Swal = {
    showValidationMessage(msg) {
      validationMessages.push(msg)
    },
  }
  globalThis.fetch = async () => ({ ok: true })

  const result = await submitCustomSlug('/api', 'proj-1', ' My-Slug ', 'Save failed', Swal)

  assert.equal(result, 'my-slug')
  assert.deepEqual(validationMessages, [])
})
