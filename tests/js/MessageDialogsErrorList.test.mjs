import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'
import { escapeHtml } from '../../assets/Components/HtmlEscape.js'

function loadMessageDialogs(fire) {
  const source = readFileSync(
    new URL('../../assets/Components/MessageDialogs.js', import.meta.url),
    'utf8',
  )
    .replace(/^import .*$/gm, '')
    .replace('export default class', 'class')
    .replaceAll("await import('sweetalert2')", '({ default: { fire } })')

  return runInNewContext(`${source}\nMessageDialogs`, {
    escapeHtml,
    fire,
    globalConfiguration: {
      messages: {
        errorTitle: 'Error',
        okayButtonText: 'OK',
      },
    },
  })
}

test('showErrorList escapes HTML in array error messages', async () => {
  const calls = []
  const MessageDialogs = loadMessageDialogs(async (options) => calls.push(options))

  await MessageDialogs.showErrorList(['<img src=x onerror=alert(1)>', 'Value must be < 10 & > 0'])

  assert.equal(calls.length, 1)
  assert.equal(
    calls[0].html,
    '<ul class="text-start"><li>&lt;img src=x onerror=alert(1)&gt;</li><li>Value must be &lt; 10 &amp; &gt; 0</li></ul>',
  )
})

test('showErrorList escapes HTML in object error values', async () => {
  const calls = []
  const MessageDialogs = loadMessageDialogs(async (options) => calls.push(options))

  await MessageDialogs.showErrorList({ name: '<b>Invalid</b>' })

  assert.equal(calls.length, 1)
  assert.equal(calls[0].html, '<ul class="text-start"><li>&lt;b&gt;Invalid&lt;/b&gt;</li></ul>')
})

test('showErrorList does not open a dialog for empty or nullish input', async () => {
  const calls = []
  const MessageDialogs = loadMessageDialogs(async (options) => calls.push(options))

  await MessageDialogs.showErrorList(null)
  await MessageDialogs.showErrorList(undefined)
  await MessageDialogs.showErrorList([])
  await MessageDialogs.showErrorList({})

  assert.equal(calls.length, 0)
})
