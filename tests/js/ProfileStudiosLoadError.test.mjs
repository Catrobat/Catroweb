import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'

// Resolve extensionless imports as Vite does, without styles.
registerHooks({
  resolve(specifier, context, next) {
    if (specifier.endsWith('.css')) {
      return { url: 'data:text/javascript,', format: 'module', shortCircuit: true }
    }
    const path = /^\.\.?\//.test(specifier) && !/\.m?js$/.test(specifier) ? '.js' : ''
    const resolved = next(specifier + path, context)
    return resolved.url.includes('/assets/') ? { ...resolved, format: 'module' } : resolved
  },
})

test('a failed load shows an error instead of an empty studio list', async (t) => {
  t.mock.method(console, 'error', () => {})

  const elements = {
    '.js-profile-studios': { dataset: { transSomethingWentWrong: 'Error' } },
    'studios-count': { textContent: '-' },
    'studio-cards': { innerHTML: '', after() {}, addEventListener() {} },
    'no-studios': { textContent: 'No studios yet', classList: { add() {}, remove() {} } },
  }
  let ready
  globalThis.document = {
    addEventListener: (type, listener) => {
      if (type === 'DOMContentLoaded') ready = listener
    },
    createElement: () => ({ append() {}, setAttribute() {}, addEventListener() {} }),
    getElementById: (id) => elements[id] ?? null,
    querySelector: (selector) => elements[selector] ?? null,
  }
  globalThis.fetch = async () => new Response(null, { status: 500 })

  await import('../../assets/User/ProfileStudios.js')
  ready()
  await setImmediate()

  assert.equal(elements['studios-count'].textContent, '-')
  assert.equal(elements['no-studios'].textContent, 'Error')
})
