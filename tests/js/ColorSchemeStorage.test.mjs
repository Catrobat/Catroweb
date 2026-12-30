import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../Components/ClipboardHelper') {
      return {
        url: 'data:text/javascript,export function copyToClipboard() {}',
        shortCircuit: true,
      }
    }
    if (specifier === '../Components/HtmlEscape') {
      return {
        url: 'data:text/javascript,export function escapeAttr(v) { return v } export function escapeHtml(v) { return v }',
        shortCircuit: true,
      }
    }
    if (specifier === './Snackbar') {
      return {
        url: 'data:text/javascript,export const SnackbarDuration = {}; export function showSnackbar() {}',
        shortCircuit: true,
      }
    }
    if (specifier.startsWith('.') && !specifier.endsWith('.js')) {
      return next(`${specifier}.js`, context)
    }
    return next(specifier, context)
  },
})

globalThis.window = {
  matchMedia: () => ({ matches: false, addEventListener() {} }),
}
globalThis.document = {
  readyState: 'complete',
  documentElement: { setAttribute() {} },
  getElementById: () => null,
}
globalThis.localStorage = {
  getItem() {
    throw new Error('SecurityError')
  },
  setItem() {
    throw new Error('QuotaExceededError')
  },
}

const { getSelectedTheme, getStoredTheme, setStoredTheme } = await import(
  '../../assets/Layout/ColorScheme.js'
)
hooks.deregister()

test('getStoredTheme and getSelectedTheme fall back safely when localStorage throws', () => {
  assert.equal(getStoredTheme(), null)
  assert.equal(getSelectedTheme(), 'auto')
})

test('setStoredTheme ignores localStorage errors', () => {
  assert.doesNotThrow(() => setStoredTheme('dark'))
})
