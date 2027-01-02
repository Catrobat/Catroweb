import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'
import { withDisabledButton } from '../../assets/Components/PendingButton.js'

const source = readFileSync(
  new URL('../../assets/controllers/docs/comments_controller.js', import.meta.url),
  'utf8',
)
  .replace(/^import .*$/gm, '')
  .replace('export default class', 'class Comments')

for (const error of [new SyntaxError('Truncated JSON'), new TypeError('Body stream interrupted')]) {
  test(`a failed posted-comment body reports an error and retains the draft: ${error.name}`, async () => {
    const body = Promise.withResolvers()
    const controller = runInNewContext(`${source}\nnew Comments()`, {
      Controller: class {},
      withDisabledButton,
      fetch: async () => ({ status: 201, json: () => body.promise }),
    })
    const button = { disabled: false }
    const messages = []
    Object.assign(controller, {
      isLoggedInValue: true,
      parentId: 'thread',
      inputTarget: { value: 'Original draft' },
      formTarget: { querySelector: () => button },
      element: { dataset: { transError: 'Could not load the response' } },
      snack: (text) => messages.push(text),
      render: () => assert.fail('No response was decoded'),
    })
    const posting = controller.post({ preventDefault() {} })
    assert.equal(button.disabled, true)
    controller.inputTarget.value = 'More text written while waiting'
    body.reject(error)
    await posting
    assert.equal(button.disabled, false)
    assert.equal(controller.parentId, 'thread')
    assert.equal(controller.inputTarget.value, 'More text written while waiting')
    assert.deepEqual(messages, ['Could not load the response'])
  })
}
