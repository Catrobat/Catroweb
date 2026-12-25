import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'
import { withDisabledButton } from '../../assets/Components/PendingButton.js'

const source = readFileSync(
  new URL('../../assets/controllers/docs/comments_controller.js', import.meta.url),
  'utf8',
).replace(/^import .*\n/gm, '')
const CommentsController = runInNewContext(
  `${source.replace('export default class', 'class CommentsController')}\nCommentsController`,
  { Controller: class {}, withDisabledButton },
)

function setup(t, pages) {
  const replies = []
  const container = { prepend: (reply) => replies.unshift(reply) }
  const comment = { dataset: { commentId: 'thread' }, querySelector: () => container }
  const toggle = {
    dataset: {},
    disabled: false,
    removed: false,
    remove() {
      this.removed = true
    },
  }
  const controller = new CommentsController()
  controller.commentsUrlValue = '/api/comments'
  const fetchPage = t.mock.method(controller, 'fetchPage', async () => pages.shift())
  t.mock.method(controller, 'render', (reply) => reply)

  return { showReplies: () => controller.showReplies(comment, toggle), fetchPage, replies, toggle }
}

test('a failed first reply request leaves the button available to retry', async (t) => {
  const { showReplies, fetchPage, replies, toggle } = setup(t, [null, { data: ['only reply'] }])

  await showReplies()
  assert.equal(toggle.removed, false)
  assert.equal(toggle.disabled, false)

  await showReplies()
  const [url, cursor] = fetchPage.mock.calls[1].arguments
  assert.equal(url, '/api/comments/thread/replies')
  assert.equal(cursor, null)
  assert.deepEqual(replies, ['only reply'])
  assert.equal(toggle.removed, true)
})

test('a failed later page resumes at its cursor without repeating loaded replies', async (t) => {
  const firstPage = Promise.withResolvers()
  const { showReplies, fetchPage, replies, toggle } = setup(t, [
    firstPage.promise,
    null,
    { data: ['older', 'oldest'] },
  ])

  const loading = showReplies()
  await showReplies()
  assert.equal(fetchPage.mock.callCount(), 1)
  assert.equal(toggle.disabled, true)
  firstPage.resolve({ data: ['newest', 'newer'], has_more: true, next_cursor: 'next' })
  await loading
  assert.deepEqual(replies, ['newer', 'newest'])
  assert.equal(toggle.removed, false)
  assert.equal(toggle.disabled, false)

  await showReplies()
  assert.deepEqual(
    fetchPage.mock.calls.map(({ arguments: [, cursor] }) => cursor),
    [null, 'next', 'next'],
  )
  assert.deepEqual(replies, ['oldest', 'older', 'newer', 'newest'])
  assert.equal(toggle.removed, true)
})
