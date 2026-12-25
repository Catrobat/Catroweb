import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'
import { withDisabledButton } from '../../assets/Components/PendingButton.js'

const source = readFileSync(
  new URL('../../assets/controllers/docs/comments_controller.js', import.meta.url),
  'utf8',
).replace(/^import .*\n/gm, '')

function createElement(tagName) {
  return {
    tagName,
    children: [],
    dataset: {},
    append(...children) {
      this.children.push(...children)
    },
    setAttribute() {},
  }
}

const CommentsController = runInNewContext(
  `${source.replace('export default class', 'class CommentsController')}\nCommentsController`,
  {
    Controller: class {},
    createPictureElement: () => createElement('picture'),
    document: { createElement },
    getPageLocales: () => 'en',
    withDisabledButton,
  },
)

function setup(t, pages) {
  const replies = []
  const container = { prepend: (reply) => replies.unshift(reply) }
  const comment = { dataset: { commentId: 'thread' }, querySelector: () => container }
  const label = { textContent: 'Show replies (4)' }
  const attributes = new Map()
  const toggle = {
    dataset: {},
    disabled: false,
    removed: false,
    querySelector: () => label,
    setAttribute: (name, value) => attributes.set(name, value),
    removeAttribute: (name) => attributes.delete(name),
    remove() {
      this.removed = true
    },
  }
  const controller = new CommentsController()
  controller.commentsUrlValue = '/api/comments'
  controller.element = { dataset: { transLoadingReplies: 'Loading replies…' } }
  const fetchPage = t.mock.method(controller, 'fetchPage', async () => pages.shift())
  t.mock.method(controller, 'render', (reply) => reply)

  return {
    showReplies: () => controller.showReplies(comment, toggle),
    fetchPage,
    replies,
    toggle,
    label,
    attributes,
  }
}

test('the replies button displays its translated label and reply count', () => {
  const controller = new CommentsController()
  controller.currentUserIdValue = '1'
  controller.profileUrlValue = '/user/__USER_ID__'
  controller.element = { dataset: { transShowReplies: 'Antworten anzeigen (%count%)' } }
  const comment = controller.render({
    id: 'thread',
    user: { id: '1' },
    created_at: '2026-12-24T00:00:00Z',
    reply_count: 4,
  })
  const body = comment.children[1]
  const toggle = body.children.find(({ className }) => className === 'docs-comments__replies')
    .children[0]
  assert.equal(toggle.tagName, 'button')
  assert.equal(toggle.children[1].textContent, 'Antworten anzeigen (4)')
})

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
  const { showReplies, fetchPage, replies, toggle, label, attributes } = setup(t, [
    firstPage.promise,
    null,
    { data: ['older', 'oldest'] },
  ])

  const loading = showReplies()
  await showReplies()
  assert.equal(fetchPage.mock.callCount(), 1)
  assert.equal(toggle.disabled, true)
  assert.equal(label.textContent, 'Loading replies…')
  assert.equal(attributes.get('aria-busy'), 'true')
  firstPage.resolve({ data: ['newest', 'newer'], has_more: true, next_cursor: 'next' })
  await loading
  assert.deepEqual(replies, ['newer', 'newest'])
  assert.equal(toggle.removed, false)
  assert.equal(toggle.disabled, false)
  assert.equal(label.textContent, 'Show replies (4)')
  assert.equal(attributes.has('aria-busy'), false)

  await showReplies()
  assert.deepEqual(
    fetchPage.mock.calls.map(({ arguments: [, cursor] }) => cursor),
    [null, 'next', 'next'],
  )
  assert.deepEqual(replies, ['oldest', 'older', 'newer', 'newest'])
  assert.equal(toggle.removed, true)
})
