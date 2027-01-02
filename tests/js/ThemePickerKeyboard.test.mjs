import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const handlers = new Map()
const menu = {
  dataset: {},
  querySelector: () => null,
  setAttribute() {},
  addEventListener: (name, fn) => handlers.set(name, fn),
}
globalThis.localStorage = { getItem: () => 'dark' }
globalThis.document = {
  readyState: 'complete',
  documentElement: { setAttribute() {} },
  getElementById: (id) => (id === 'top-app-bar__btn-color-scheme' ? menu : null),
}
globalThis.window = { matchMedia: () => ({ addEventListener() {} }) }
let opened
const ready = new Promise((resolve) => {
  opened = resolve
})
globalThis.__themeSwal = {
  fire: async (options) => {
    opened(options)
    return { isConfirmed: false }
  },
}
const hooks = registerHooks({
  resolve(specifier, context, next) {
    const mocks = {
      sweetalert2: 'export default globalThis.__themeSwal',
      '../Components/ClipboardHelper': 'export const copyToClipboard = () => {}',
      './Snackbar': 'export const showSnackbar = () => {}; export const SnackbarDuration = {}',
    }
    if (mocks[specifier])
      return {
        url: `data:text/javascript,${encodeURIComponent(mocks[specifier])}`,
        shortCircuit: true,
      }
    return next(specifier === '../Components/HtmlEscape' ? `${specifier}.js` : specifier, context)
  },
})
await import('../../assets/Layout/ColorScheme.js')
handlers.get('click')()
const options = await ready
hooks.deregister()

test('theme radio arrows wrap, update selection and keep one tab stop', () => {
  let focused
  const radios = ['light', 'dark', 'auto'].map((value) => ({
    dataset: { themeValue: value },
    listeners: {},
    attributes: {},
    classList: { toggle() {} },
    querySelector: () => null,
    setAttribute(name, value) {
      this.attributes[name] = value
    },
    addEventListener(name, fn) {
      this.listeners[name] = fn
    },
    focus() {
      focused = value
    },
  }))
  const input = { value: 'dark' }
  options.didOpen({
    querySelector: (s) => (s === '.theme-picker' ? {} : input),
    querySelectorAll: () => radios,
  })
  assert.equal(focused, 'dark')
  for (const [index, key, expected] of [
    [1, 'ArrowRight', 'auto'],
    [2, 'ArrowDown', 'light'],
    [0, 'ArrowLeft', 'auto'],
    [2, 'ArrowUp', 'dark'],
  ]) {
    let prevented = false
    radios[index].listeners.keydown({
      key,
      preventDefault() {
        prevented = true
      },
    })
    assert.equal(prevented, true)
    assert.equal(input.value, expected)
    assert.equal(focused, expected)
    assert.deepEqual(
      radios.map((r) => r.tabIndex),
      radios.map((r) => (r.dataset.themeValue === expected ? 0 : -1)),
    )
    assert.deepEqual(
      radios.map((r) => r.attributes['aria-checked']),
      radios.map((r) => String(r.dataset.themeValue === expected)),
    )
  }
  radios[0].listeners.keydown({
    key: 'Tab',
    preventDefault() {
      assert.fail('Tab must remain native')
    },
  })
  radios[0].listeners.click()
  assert.equal(input.value, 'light')
  assert.equal(radios[0].tabIndex, 0)
  assert.equal((options.html.match(/tabindex="0"/g) || []).length, 1)
})
