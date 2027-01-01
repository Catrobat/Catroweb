import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

for (const edited of [false, true]) {
  test(`posting a studio comment ${edited ? 'preserves a newer draft' : 'clears the submitted draft'}`, async () => {
    const pending = Promise.withResolvers()
    const source = readFileSync(
      new URL('../../assets/controllers/studio/comment_controller.js', import.meta.url),
      'utf8',
    )
      .replace(/^import .*$/gm, '')
      .replace('export default class', 'class Comments')
    const controller = runInNewContext(`${source}\nnew Comments()`, {
      Controller: class {},
      AcceptLanguage: class {
        get() {
          return 'en'
        }
      },
      fetch: () => pending.promise,
    })
    controller.hasMessageInputTarget = true
    controller.messageInputTarget = { value: 'First comment', style: {} }
    controller.hasCommentButtonsTarget = true
    controller.commentButtonsTarget = { style: { display: 'flex' } }
    const rendered = []
    let count = 0
    controller.renderComment = (comment) => rendered.push(comment)
    controller.updateCount = (delta) => {
      count += delta
    }
    const request = controller.sendComment()
    if (edited) controller.messageInputTarget.value = 'Next comment'
    pending.resolve({ status: 201, json: async () => ({ id: 1 }) })
    await request
    assert.equal(controller.messageInputTarget.value, edited ? 'Next comment' : '')
    assert.equal(controller.commentButtonsTarget.style.display, edited ? 'flex' : 'none')
    assert.equal(rendered.length, 1)
    assert.equal(count, 1)
  })
}
