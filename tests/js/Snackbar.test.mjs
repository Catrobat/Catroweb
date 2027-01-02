import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === './Snackbar.css') {
      return { url: 'data:text/javascript,', format: 'module', shortCircuit: true }
    }
    return { ...next(specifier, context), format: 'module' }
  },
})
const { showSnackbar, replaceSnackbar, SnackbarDuration } = await import(
  '../../assets/Layout/Snackbar.js'
)
hooks.deregister()

function setUpSnackbar(t) {
  t.mock.timers.enable({ apis: ['setTimeout'] })
  const snackbar = { style: {}, children: [{ style: {} }], querySelector: () => null }
  const label = { style: {}, textContent: '' }
  globalThis.document = {
    querySelector: (selector) => (selector === '#share-snackbar' ? snackbar : label),
    querySelectorAll: () => [snackbar],
  }
  globalThis.window = {
    setTimeout: (...args) => setTimeout(...args),
    // Snackbar.css hides the snackbar until the script sets the inline styles.
    getComputedStyle: ({ style }) => ({
      display: style.display ?? 'none',
      opacity: style.opacity ?? '0',
    }),
  }
  t.after(() => {
    delete globalThis.document
    delete globalThis.window
  })

  return {
    visibleText: () => (snackbar.style.display === 'block' ? label.textContent : null),
    // Small steps, so that timers started by other timers run at the right time.
    pass(ms) {
      for (let passed = 0; passed < ms; passed += 10) t.mock.timers.tick(10)
    },
  }
}

test('a message queued behind another one stays for its whole duration', (t) => {
  const { visibleText, pass } = setUpSnackbar(t)

  showSnackbar('#share-snackbar', 'first')
  pass(1100)
  showSnackbar('#share-snackbar', 'second')
  assert.equal(visibleText(), 'first')

  pass(4900) // 6.0 s: the first one is gone
  assert.equal(visibleText(), 'second')

  pass(3000) // 9.0 s
  assert.equal(visibleText(), 'second')

  pass(2000) // 11.0 s
  assert.equal(visibleText(), null)
})

test('a message sent while the previous one fades out is not hidden with it', (t) => {
  const { visibleText, pass } = setUpSnackbar(t)

  showSnackbar('#share-snackbar', 'first')
  pass(4700) // fading out since 4.5 s
  showSnackbar('#share-snackbar', 'second')

  pass(1300)
  assert.equal(visibleText(), 'second')
})

test('repeated dismissal cannot hide a replacement message with an older fade timer', (t) => {
  const { visibleText, pass } = setUpSnackbar(t)
  let dismiss
  document.createElement = () => ({
    setAttribute() {},
    addEventListener(_type, callback) {
      dismiss = callback
    },
  })
  document.querySelector('#share-snackbar').children[0].appendChild = () => {}
  showSnackbar('#share-snackbar', 'error', SnackbarDuration.error)
  dismiss()
  pass(100)
  dismiss()
  pass(100)
  replaceSnackbar('#share-snackbar', 'replacement')
  pass(400)
  assert.equal(visibleText(), 'replacement')
  pass(4000)
  assert.equal(visibleText(), 'replacement')
  pass(500)
  assert.equal(visibleText(), null)
})
