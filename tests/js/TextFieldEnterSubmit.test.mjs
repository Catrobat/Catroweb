import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(
  new URL('../../assets/Components/TextField.js', import.meta.url),
  'utf8',
)
  .replace(/^import .*$/gm, '')
  .replace(/^export /gm, '')

let onKeydown
runInNewContext(source, {
  document: {
    addEventListener: (type, listener) => {
      if (type === 'keydown') onKeydown = listener
    },
  },
})

/** A field inside a form; `button` is what the form finds as its submit button. */
function makeField({ type = 'text', button = { clicks: 0, click: () => button.clicks++ } } = {}) {
  const field = {
    type,
    closest: (selector) => {
      if (selector === 'md-filled-text-field') return field
      return {
        querySelector: (query) => (query === 'button[type="submit"]' ? button : null),
      }
    },
  }
  return { field, button }
}

function press(target, properties = {}) {
  let prevented = false
  onKeydown({
    key: 'Enter',
    target,
    preventDefault: () => {
      prevented = true
    },
    ...properties,
  })
  return prevented
}

test('Enter in a text field clicks the submit button of its form', () => {
  const { field, button } = makeField()

  assert.equal(press(field), true)
  assert.equal(button.clicks, 1)
})

test('other keys, a held Enter and an input method do not submit', () => {
  const { field, button } = makeField()

  press(field, { key: 'a' })
  press(field, { repeat: true })
  press(field, { isComposing: true })
  assert.equal(button.clicks, 0)
})

test('a multi-line field keeps Enter for new lines', () => {
  const { field, button } = makeField({ type: 'textarea' })

  assert.equal(press(field), false)
  assert.equal(button.clicks, 0)
})

test('Enter on a button inside the field does not submit', () => {
  const { field, button } = makeField()

  press({ closest: () => field })
  assert.equal(button.clicks, 0)
})

test('a form without a submit button keeps the default behaviour', () => {
  const { field } = makeField({ button: null })

  assert.equal(press(field), false)
})

test('Enter outside a text field is ignored', () => {
  assert.equal(press({ closest: () => null }), false)
})
