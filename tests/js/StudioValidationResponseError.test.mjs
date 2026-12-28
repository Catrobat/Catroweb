import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

for (const failure of ['body-read', 'invalid-json', 'valid']) {
  test(`studio creation reports a ${failure} validation response failure`, async () => {
    const handlers = {}
    const messages = []
    const validationMessages = []
    const elements = new Map()
    const element = (id) => {
      if (!elements.has(id))
        elements.set(id, {
          style: {},
          textContent: '',
          dataset: { transError: 'Please retry' },
          classList: { add() {}, remove() {} },
          reportValidity: () => true,
          querySelector: () => ({ value: 'name' }),
          addEventListener: (event, callback) => {
            handlers[`${id}:${event}`] = callback
          },
        })
      return elements.get(id)
    }
    const source = readFileSync(
      new URL('../../assets/Studio/CreatePage.js', import.meta.url),
      'utf8',
    ).replace(/^import .*$/gm, '')
    runInNewContext(source, {
      document: { addEventListener: (_, fn) => fn(), getElementById: element },
      FormData,
      AcceptLanguage: class {
        get() {
          return 'en'
        }
      },
      extractFieldErrors: (data) => data,
      showValidationMessage: (...args) => validationMessages.push(args),
      SnackbarDuration: { error: 5000 },
      showSnackbar: (...args) => messages.push(args),
      fetch: async () => ({
        status: 422,
        text: async () => {
          if (failure === 'body-read') throw new TypeError('Connection lost')
          return failure === 'valid' ? JSON.stringify({ name: 'Name required' }) : 'invalid json'
        },
      }),
    })
    handlers['top-app-bar__btn-save:click']({ preventDefault() {} })
    await new Promise(setImmediate)
    assert.equal(messages.length, failure === 'valid' ? 0 : 1)
    if (failure === 'valid') assert.equal(validationMessages[0][0], 'Name required')
    else assert.equal(messages[0][1], 'Please retry')
    assert.equal(element('top-app-bar__btn-save').disabled, false)
  })
}
