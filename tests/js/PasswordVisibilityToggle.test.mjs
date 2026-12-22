import assert from 'node:assert/strict'
import test from 'node:test'

import { PasswordVisibilityToggle } from '../../assets/Components/PasswordVisibilityToggle.js'

function setup(t, type, explicitTarget = true, material = false) {
  const field = { type }
  const attributes = new Map()
  const icon = { textContent: 'visibility' }
  let click
  const button = {
    matches: (selector) => material && selector === 'md-icon-button',
    dataset: explicitTarget ? { passwordField: 'password' } : {},
    parentElement: { querySelector: () => field },
    querySelector: () => icon,
    setAttribute: (name, value) => attributes.set(name, value),
    addEventListener: (_, listener) => {
      click = listener
    },
  }
  globalThis.document = {
    querySelectorAll: () => [button],
    getElementById: () => field,
  }
  t.after(() => delete globalThis.document)
  new PasswordVisibilityToggle()
  return { button, field, icon, attributes, click: () => click({ preventDefault() {} }) }
}

test('Material buttons expose visibility through their internal toggle state', (t) => {
  const { button, field, click } = setup(t, 'password', true, true)
  assert.equal(button.toggle, true)
  assert.equal(button.selected, false)
  click()
  assert.equal(field.type, 'text')
  assert.equal(button.selected, true)
  click()
  assert.equal(field.type, 'password')
  assert.equal(button.selected, false)
})

test('password visibility is exposed to assistive technology before and after toggling', (t) => {
  const { field, icon, attributes, click } = setup(t, 'password')
  assert.equal(attributes.get('aria-pressed'), 'false')
  click()
  assert.equal(field.type, 'text')
  assert.equal(icon.textContent, 'visibility_off')
  assert.equal(attributes.get('aria-pressed'), 'true')
  click()
  assert.equal(field.type, 'password')
  assert.equal(icon.textContent, 'visibility')
  assert.equal(attributes.get('aria-pressed'), 'false')
})

test('initial state reflects an already visible password using the fallback input', (t) => {
  const { attributes, click } = setup(t, 'text', false)
  assert.equal(attributes.get('aria-pressed'), 'true')
  click()
  assert.equal(attributes.get('aria-pressed'), 'false')
})
