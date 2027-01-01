import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(new URL('../../assets/Layout/TopBar.js', import.meta.url), 'utf8')
const functions = ['showCustomTopBarTitle', 'showDefaultTopBarTitle']
  .map((name) =>
    source.match(new RegExp(`export function ${name}\\([^]*?^}`, 'm'))[0].replace('export ', ''),
  )
  .join('\n')

function setup() {
  const buttons = []
  const title = { innerHTML: 'Community', textContent: '', setAttribute() {}, removeAttribute() {} }
  const sidebar = {
    style: {},
    parentNode: {
      insertBefore(button) {
        buttons.push(button)
      },
    },
  }
  const context = {
    title,
    toggleSidebarButton: sidebar,
    backButton: null,
    customBackButton: null,
    defaultTitle: 'Community',
    defaultAppBarHref: '/app/',
    mdcObject: null,
    document: {
      querySelector: () => ({ style: {} }),
      createElement: () => ({
        style: {},
        setAttribute() {},
        addEventListener(_name, callback) {
          this.click = callback
        },
        remove() {
          const index = buttons.indexOf(this)
          if (index !== -1) buttons.splice(index, 1)
        },
      }),
    },
  }
  runInNewContext(functions, context)
  return { buttons, context }
}

test('replacing a custom title retains only its current back button and callback', (t) => {
  const { buttons, context } = setup()
  const previous = t.mock.fn()
  const current = t.mock.fn()
  context.showCustomTopBarTitle('Translations', previous)
  context.showCustomTopBarTitle('Edit translation', current)
  assert.equal(buttons.length, 1)
  buttons[0].click()
  assert.equal(previous.mock.callCount(), 0)
  assert.equal(current.mock.callCount(), 1)
  assert.equal(context.title.textContent, 'Edit translation')
})

test('closing and reopening full views does not accumulate hidden back buttons', () => {
  const { buttons, context } = setup()
  for (let i = 0; i < 3; i++) {
    context.showCustomTopBarTitle('Projects', () => {})
    assert.equal(buttons.length, 1)
    context.showDefaultTopBarTitle()
    assert.equal(buttons.length, 0)
    assert.equal(context.title.innerHTML, 'Community')
    assert.equal(context.toggleSidebarButton.style.display, 'block')
  }
})

test('a custom title without a back action discards the preceding custom button', () => {
  const { buttons, context } = setup()
  context.showCustomTopBarTitle('Projects', () => {})
  context.showCustomTopBarTitle('Title only')
  assert.equal(buttons.length, 0)
})
