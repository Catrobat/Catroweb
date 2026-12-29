import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(new URL('../../assets/Layout/Sidebar.js', import.meta.url), 'utf8')
  .replace(/^import .*$/gm, '')
  .replace(/^export /gm, '')

// Loads the sidebar, presses Escape and tells whether the sidebar is still open.
function pressEscape({ width, handled = false, inModal = false, dialogOpen = false }) {
  const classes = new Set(width < 768 ? ['active'] : [])
  const sidebar = {
    classList: {
      add: (name) => classes.add(name),
      remove: (name) => classes.delete(name),
      contains: (name) => classes.has(name),
    },
  }
  const keydownListeners = []
  let wentBack = false
  runInNewContext(source, {
    document: {
      body: { classList: { remove() {} } },
      getElementById: (id) => (id === 'sidebar' ? sidebar : null),
      querySelector: (selector) => (selector === 'dialog[open]' && dialogOpen ? {} : null),
      addEventListener: (type, listener) => {
        if (type === 'keydown') keydownListeners.push(listener)
      },
    },
    window: {
      innerWidth: width,
      // On a narrow screen the sidebar closes by going back in the history
      history: {
        back: () => {
          wentBack = true
        },
      },
    },
  })

  const event = {
    key: 'Escape',
    defaultPrevented: handled,
    target: { closest: (selector) => (selector === '.modal' && inModal ? {} : null) },
  }
  for (const listener of keydownListeners) listener(event)

  return width < 768 ? !wentBack : !classes.has('inactive')
}

for (const [screen, width] of [
  ['wide', 1280],
  ['narrow', 375],
]) {
  test(`Escape closes the sidebar on a ${screen} screen`, () => {
    assert.equal(pressEscape({ width }), false)
  })

  test(`Escape keeps the sidebar on a ${screen} screen when something above it takes the key`, () => {
    assert.equal(pressEscape({ width, handled: true }), true, 'a menu or picker handled it')
    assert.equal(pressEscape({ width, inModal: true }), true, 'it closes a modal')
    assert.equal(pressEscape({ width, dialogOpen: true }), true, 'it closes a dialog')
  })
}
