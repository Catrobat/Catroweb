import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(new URL('../../assets/Layout/Sidebar.js', import.meta.url), 'utf8')
  .replace(/^import .*$/gm, '')
  .replace(/^export /gm, '')
const remixGraphSource = readFileSync(
  new URL('../../assets/Project/RemixGraphInline.js', import.meta.url),
  'utf8',
).replace(/^import .*$/gm, '')

function setupSidebar({ width, dialogOpen = false, remixMenuOpen = false }) {
  const classes = new Set(width < 768 ? ['active'] : [])
  const sidebar = {
    classList: {
      add: (name) => classes.add(name),
      remove: (name) => classes.delete(name),
      contains: (name) => classes.has(name),
    },
  }
  const readyListeners = []
  const documentKeydown = []
  const bodyKeydown = []
  const hidden = new Set()
  const classList = { add: (name) => hidden.add(name), contains: (name) => hidden.has(name) }
  const menu = { classList }
  const graphElement = {
    dataset: { projectId: '1' },
    addEventListener() {},
    classList: { add() {} },
  }
  let wentBack = false
  const context = {
    document: {
      body: {
        classList: { remove() {} },
        addEventListener(type, listener) {
          if (type === 'keydown') bodyKeydown.push(listener)
        },
      },
      getElementById(id) {
        if (id === 'sidebar') return sidebar
        if (!remixMenuOpen || !id.startsWith('remix-graph-')) return null
        return id === 'remix-graph-menu' ? menu : graphElement
      },
      querySelector: (selector) => (selector === 'dialog[open]' && dialogOpen ? {} : null),
      addEventListener: (type, listener) => {
        if (type === 'keydown') documentKeydown.push(listener)
        if (type === 'DOMContentLoaded') readyListeners.push(listener)
      },
    },
    window: {
      innerWidth: width,
      addEventListener() {},
      // On a narrow screen the sidebar closes by going back in the history
      history: {
        back: () => {
          wentBack = true
        },
      },
    },
  }
  runInNewContext(source, context)
  if (remixMenuOpen) {
    readyListeners.length = 0
    runInNewContext(remixGraphSource, context)
    for (const listener of readyListeners) listener()
  }

  return {
    menuIsOpen: () => !menu.classList.contains('d-none'),
    pressEscape({ handled = false, inModal = false } = {}) {
      const event = {
        key: 'Escape',
        defaultPrevented: handled,
        preventDefault() {
          this.defaultPrevented = true
        },
        target: { closest: (selector) => (selector === '.modal' && inModal ? {} : null) },
      }
      for (const listener of [...bodyKeydown, ...documentKeydown]) listener(event)
      return width < 768 ? !wentBack : !classes.has('inactive')
    },
  }
}

function pressEscape({ width, dialogOpen, ...event }) {
  return setupSidebar({ width, dialogOpen }).pressEscape(event)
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

  test(`Escape closes the remix menu before the sidebar on a ${screen} screen`, () => {
    const { menuIsOpen, pressEscape } = setupSidebar({ width, remixMenuOpen: true })
    assert.equal(pressEscape({ handled: true }), true)
    assert.equal(menuIsOpen(), true, 'a key handled by another control leaves the menu open')
    assert.equal(pressEscape(), true)
    assert.equal(menuIsOpen(), false)
    assert.equal(pressEscape(), false)
  })
}
