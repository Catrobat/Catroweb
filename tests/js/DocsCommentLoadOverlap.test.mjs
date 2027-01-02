import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(
  new URL('../../assets/controllers/docs/comments_controller.js', import.meta.url),
  'utf8',
)
  .replace(/^import .*$/gm, '')
  .replace('export default class', 'class Comments')

for (const postFirst of [true, false]) {
  test(`a comment returned by POST and an overlapping list load is rendered once (POST first: ${postFirst})`, async () => {
    const page = Promise.withResolvers()
    const posted = Promise.withResolvers()
    const controller = runInNewContext(`${source}\nnew Comments()`, {
      Controller: class {},
      CSS: { escape: (s) => s },
      fetch: () => posted.promise,
    })
    const children = []
    Object.assign(controller, {
      isLoggedInValue: true,
      inputTarget: { value: 'New tip' },
      listTarget: {
        querySelector: (selector) => children.find((c) => `#comment-${c.id}` === selector),
        append: (c) => children.push(c),
        prepend: (c) => children.unshift(c),
        get childElementCount() {
          return children.length
        },
      },
      moreTarget: {},
      emptyTarget: {},
      fetchPage: () => page.promise,
      render: (c) => c,
    })
    const loading = controller.load()
    const posting = controller.sendComment()
    const comment = { id: 'new', message: 'New tip' }
    const finishPost = async () => {
      posted.resolve({ status: 201, json: async () => comment })
      await posting
    }
    const finishPage = async () => {
      page.resolve({ data: [comment, { id: 'older' }], has_more: false, next_cursor: null })
      await loading
    }
    if (postFirst) {
      await finishPost()
      await finishPage()
    } else {
      await finishPage()
      await finishPost()
    }
    assert.deepEqual(
      children.map((c) => c.id),
      ['new', 'older'],
    )
    assert.equal(controller.inputTarget.value, '')
    assert.equal(controller.emptyTarget.hidden, true)
  })
}
