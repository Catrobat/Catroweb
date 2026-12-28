import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

for (const failure of ['network', 'http']) {
  test(`profile studio ${failure} failure preserves the count and displays an error`, async () => {
    const empty = { textContent: '', classList: { add() {}, remove() {} } }
    const count = { textContent: '12' }
    const cards = { id: 'studio-cards', after() {}, addEventListener() {} }
    const elements = { 'studio-cards': cards, 'no-studios': empty, 'studios-count': count }
    const source = readFileSync(
      new URL('../../assets/User/ProfileStudios.js', import.meta.url),
      'utf8',
    ).replace(/^import .*$/gm, '')
    runInNewContext(source, {
      document: {
        addEventListener: (event, callback) => {
          if (event === 'DOMContentLoaded') callback()
        },
        querySelector: () => ({
          dataset: { transSomethingWentWrong: 'Please retry', transNoStudios: 'No studios yet' },
        }),
        getElementById: (id) => elements[id],
        createElement: () => ({ setAttribute() {}, append() {}, addEventListener() {} }),
      },
      console: { error() {} },
      fetch: async () => {
        if (failure === 'network') throw new TypeError('Offline')
        return { ok: false, status: 503 }
      },
    })
    await new Promise(setImmediate)
    assert.equal(empty.textContent, 'Please retry')
    assert.equal(count.textContent, '12')
  })
}
