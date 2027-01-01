import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(
  new URL('../../assets/Layout/LanguageMenu.js', import.meta.url),
  'utf8',
).replace(/^import .*$/gm, '')

test('dismissing the language dialog restores the current page language', () => {
  const listeners = {}
  const dialog = {
    addEventListener: (type, listener) => {
      listeners[type] = listener
    },
  }
  const makeRadio = (defaultChecked) => ({
    defaultChecked,
    checked: !defaultChecked,
    addEventListener() {},
    closest: () => ({
      classList: { add() {}, remove() {} },
      querySelector: () => ({ remove() {} }),
    }),
  })
  const radios = [makeRadio(true), makeRadio(false)]
  const document = {
    body: { style: { overflow: 'hidden' } },
    querySelector: (selector) =>
      selector === '.language-body' ? dialog : { addEventListener() {} },
    querySelectorAll: () => radios,
    addEventListener: (_type, listener) => listener(),
  }

  runInNewContext(source, { document, getCookie: () => null })
  listeners.close()

  assert.deepEqual(
    radios.map((radio) => radio.checked),
    [true, false],
  )
  assert.equal(document.body.style.overflow, '')
})

test('pressing Enter on a language radio option applies it and closes the dialog', () => {
  let closed = false
  let savedCookie = null
  let reloaded = false
  const dialog = {
    addEventListener() {},
    close() {
      closed = true
    },
  }
  const makeRadio = (value, defaultChecked) => {
    const listeners = {}
    return {
      value,
      defaultChecked,
      checked: defaultChecked,
      addEventListener: (type, listener) => {
        listeners[type] = listener
      },
      dispatch: (type, event) => listeners[type]?.(event),
      closest: () => ({
        classList: { add() {}, remove() {} },
        querySelector: () => ({ remove() {} }),
      }),
    }
  }
  const radios = [makeRadio('en', true), makeRadio('de_DE', false)]
  const document = {
    body: { style: { overflow: 'hidden' } },
    querySelector: (selector) =>
      selector === '.language-body' ? dialog : { addEventListener() {} },
    querySelectorAll: () => radios,
    addEventListener: (_type, listener) => listener(),
  }

  runInNewContext(source, {
    document,
    setCookie: (name, value) => {
      savedCookie = [name, value]
    },
    window: {
      location: {
        reload: () => {
          reloaded = true
        },
      },
    },
  })

  radios[1].dispatch('keydown', { key: 'Enter', preventDefault() {} })

  assert.equal(radios[1].checked, true)
  assert.deepEqual(savedCookie, ['hl', 'de_DE'])
  assert.equal(reloaded, true)
  assert.equal(closed, true)
})
