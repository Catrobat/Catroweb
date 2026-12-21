import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

test('switching tabs only deactivates panels controlled by that tab bar', async (t) => {
  function pane(active) {
    const classes = new Set(active ? ['show', 'active'] : [])
    return {
      classList: {
        add: (...names) => {
          for (const name of names) classes.add(name)
        },
        remove: (...names) => {
          for (const name of names) classes.delete(name)
        },
        contains: (name) => classes.has(name),
      },
    }
  }
  const panels = { first: pane(true), second: pane(false), unrelated: pane(true) }
  let change
  const bar = {
    activeTabIndex: 1,
    querySelectorAll: () => ['first', 'second'].map((id) => ({ getAttribute: () => id })),
    addEventListener: (_, listener) => {
      change = listener
    },
  }
  globalThis.document = {
    querySelectorAll: () => [bar],
    getElementById: (id) => panels[id],
    querySelector: () => panels.unrelated,
  }
  t.after(() => delete globalThis.document)
  // Material custom elements and CSS are supplied by Vite in the browser.
  const hooks = registerHooks({
    resolve(specifier, context, next) {
      if (specifier.startsWith('@material/') || specifier.endsWith('.css')) {
        return { url: 'data:text/javascript,', shortCircuit: true }
      }
      return next(specifier, context)
    },
  })
  try {
    await import('../../assets/Components/TabBar.js')
  } finally {
    hooks.deregister()
  }

  change()
  assert.equal(panels.first.classList.contains('active'), false)
  assert.equal(panels.first.classList.contains('show'), false)
  assert.equal(panels.second.classList.contains('active'), true)
  assert.equal(panels.second.classList.contains('show'), true)
  assert.equal(panels.unrelated.classList.contains('active'), true)
  assert.equal(panels.unrelated.classList.contains('show'), true)

  bar.activeTabIndex = 0
  change()
  assert.equal(panels.first.classList.contains('active'), true)
  assert.equal(panels.second.classList.contains('active'), false)

  bar.activeTabIndex = -1
  assert.doesNotThrow(change)
  assert.equal(panels.first.classList.contains('active'), true)
})
