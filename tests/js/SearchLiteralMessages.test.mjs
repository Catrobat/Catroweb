import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(
  new URL('../../assets/Search/SearchPage.js', import.meta.url),
  'utf8',
).replace(/^import .*$/gm, '')

for (const value of ['plain text', '$&', '$`', "$'", '$$', '<example>']) {
  test(`search feedback preserves the literal value ${JSON.stringify(value)}`, () => {
    const children = []
    const messages = []
    const context = {
      document: { addEventListener() {}, createElement: () => ({}) },
      showSnackbar: (_selector, message) => messages.push(message),
      fetch: () => new Promise(() => {}),
    }
    runInNewContext(source, context)
    const container = { querySelector: () => null, appendChild: (child) => children.push(child) }
    context.arrangeSections(container, [], [], value, { noResults: 'No results for “%query%”.' })
    assert.equal(children[0].textContent, `No results for “${value}”.`)

    const card = {
      querySelector: () => ({ classList: { remove() {} } }),
      setAttribute() {},
      classList: { add() {} },
    }
    context.importScratchProject(card, value, '123', '', 'app', {
      scratchConverting: 'Converting',
      scratchConvertingSnackbar: 'Converting “%name%” — please wait.',
    })
    assert.deepEqual(messages, [`Converting “${value}” — please wait.`])
  })
}
