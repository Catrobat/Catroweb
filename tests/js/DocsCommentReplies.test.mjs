import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'
import { withDisabledButton } from '../../assets/Components/PendingButton.js'

const source = readFileSync(
  new URL('../../assets/controllers/docs/comments_controller.js', import.meta.url),
  'utf8',
).replace(/^import .*\r?\n/gm, '')
const context = {
  Controller: class {},
  withDisabledButton,
  CSS: { escape: (s) => s },
  createPictureElement: () => createElement('picture'),
  document: { createElement },
  getPageLocales: () => ['en'],
}
const CommentsController = runInNewContext(
  `${source.replace('export default class', 'class CommentsController')}\nCommentsController`,
  context,
)
const translations = {
  transShowReplies: 'Show replies (%count%)',
  transLoadingReplies: 'Loading replies…',
}

// Like a DOMStringMap, which stores every value as a string.
function dataset(values = {}) {
  const strings = new Proxy(
    {},
    {
      set(target, key, value) {
        target[key] = String(value)
        return true
      },
    },
  )
  return Object.assign(strings, values)
}
const reply = (id, createdAt) => ({ id, parent_id: 'thread', created_at: createdAt })
const page = (data, nextCursor = null) => ({
  data,
  has_more: nextCursor !== null,
  next_cursor: nextCursor,
})
const inOrder =
  (...responses) =>
  () =>
    responses.shift()
// Each page once, and only for the cursor that leads to it.
const byCursor = (pages) => (cursor) => {
  assert.ok(pages.has(cursor), `unexpected cursor ${cursor}`)
  const response = pages.get(cursor)
  pages.delete(cursor)
  return response
}

// A comment with `replyCount` replies that are not opened yet; its replies container holds the toggle.
function setup(t, respond, replyCount = 2) {
  const children = []
  const label = { textContent: `Show replies (${replyCount})` }
  const attributes = new Map()
  const toggle = {
    dataset: dataset({ commentAction: 'replies', replyCount }),
    disabled: false,
    removed: false,
    querySelector(selector) {
      assert.equal(selector, '.docs-comments__replies-label')
      return label
    },
    setAttribute: (name, value) => attributes.set(name, String(value)),
    removeAttribute: (name) => attributes.delete(name),
    hasAttribute: (name) => attributes.has(name),
    remove() {
      this.removed = true
      children.splice(children.indexOf(this), 1)
    },
  }
  children.push(toggle)
  const container = {
    children,
    prepend(el) {
      children.unshift(el)
    },
    append(el) {
      children.push(el)
    },
    insertBefore(el, ref) {
      const index = ref === null ? children.length : children.indexOf(ref)
      if (index === -1) throw new Error('The reference node is not a child of this node.')
      children.splice(index, 0, el)
    },
    querySelector(selector) {
      assert.equal(selector, '[data-comment-action="replies"]')
      return children.find((el) => el.dataset.commentAction === 'replies') ?? null
    },
  }
  const comment = { dataset: { commentId: 'thread' }, querySelector: () => container }
  context.document = {
    createElement,
    getElementById: () => ({ after() {} }),
    querySelector(selector) {
      assert.equal(selector, '#comment-thread .docs-comments__replies')
      return container
    },
  }

  const controller = new CommentsController()
  Object.assign(controller, {
    commentsUrlValue: '/api/comments',
    listUrlValue: '/api/docs/pages/tutorials/jump/comments',
    isLoggedInValue: true,
    element: { dataset: translations, querySelector: () => ({ after() {} }) },
    inputTarget: { value: '', focus() {} },
    emptyTarget: {},
    cancelTarget: {},
    formTarget: {},
  })
  const fetchPage = t.mock.method(controller, 'fetchPage', async (url, cursor) => {
    assert.equal(url, '/api/comments/thread/replies')
    return respond(cursor)
  })
  t.mock.method(controller, 'render', ({ id, created_at }) => ({
    dataset: { commentId: id, createdAt: created_at },
  }))

  return {
    controller,
    showReplies: () => controller.showReplies(comment, toggle),
    // Sends `answer.id` as a reply; the server answers `answer` once `answered` resolves.
    post(answer, answered = Promise.resolve()) {
      controller.parentId = 'thread'
      controller.inputTarget.value = answer.id
      context.fetch = async (_url, options) => {
        assert.equal(options.method, 'POST')
        await answered
        return { status: 201, json: async () => answer }
      }
      return controller.sendComment()
    },
    fetchPage,
    toggle,
    label,
    attributes,
    count: () => toggle.dataset.replyCount,
    shown: () => children.filter((el) => el !== toggle).map((el) => el.dataset.commentId),
  }
}

test('posting a reply clears the form when the draft and thread stay unchanged', async (t) => {
  const { controller, post, shown } = setup(t)
  await post(reply('first reply', '2026-12-02T10:00:00Z'))

  assert.deepEqual(shown(), ['first reply'])
  assert.equal(controller.inputTarget.value, '')
  assert.equal(controller.parentId, null)
  assert.equal(controller.cancelTarget.hidden, true)
})

for (const [caseName, draft, parentId, expectedDraft] of [
  [
    'preserves an edited draft',
    'first reply with an addition',
    'thread',
    'first reply with an addition',
  ],
  ['clears the posted draft after switching threads', 'first reply', 'another-thread', ''],
  ['clears the posted draft after cancelling reply mode', 'first reply', null, ''],
  ['preserves an edited draft in a new thread', 'new reply', 'another-thread', 'new reply'],
]) {
  test(`posting a reply ${caseName}`, async (t) => {
    const { controller, post, shown } = setup(t)
    const request = Promise.withResolvers()
    const pending = post(reply('first reply', '2026-12-02T10:00:00Z'), request.promise)

    controller.inputTarget.value = draft
    if (parentId === null) controller.cancelReply()
    else controller.startReply(parentId)
    request.resolve()
    await pending

    assert.deepEqual(shown(), ['first reply'])
    assert.equal(controller.inputTarget.value, expectedDraft)
    assert.equal(controller.parentId, parentId)
    assert.equal(controller.cancelTarget.hidden, parentId === null)
    assert.equal(controller.emptyTarget.hidden, true)
  })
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
  const { showReplies, fetchPage, shown, toggle } = setup(
    t,
    inOrder(null, page([reply('only reply', '2026-12-02T10:00:00+00:00')])),
  )

  await showReplies()
  assert.equal(toggle.removed, false)
  assert.equal(toggle.disabled, false)

  await showReplies()
  const [url, cursor] = fetchPage.mock.calls[1].arguments
  assert.equal(url, '/api/comments/thread/replies')
  assert.equal(cursor, null)
  assert.deepEqual(shown(), ['only reply'])
  assert.equal(toggle.removed, true)
})

test('a failed later page resumes at its cursor without repeating loaded replies', async (t) => {
  const firstPage = Promise.withResolvers()
  const { showReplies, fetchPage, shown, toggle, label, attributes } = setup(
    t,
    inOrder(
      firstPage.promise,
      null,
      page([
        reply('older', '2026-12-02T10:00:00+00:00'),
        reply('oldest', '2026-12-01T10:00:00+00:00'),
      ]),
    ),
    4,
  )

  const loading = showReplies()
  await showReplies()
  assert.equal(fetchPage.mock.callCount(), 1)
  assert.equal(toggle.disabled, true)
  assert.equal(label.textContent, 'Loading replies…')
  assert.equal(attributes.get('aria-busy'), 'true')
  firstPage.resolve(
    page(
      [reply('newest', '2026-12-04T10:00:00+00:00'), reply('newer', '2026-12-03T10:00:00+00:00')],
      'next',
    ),
  )
  await loading
  assert.deepEqual(shown(), ['newer', 'newest'])
  assert.equal(toggle.removed, false)
  assert.equal(toggle.disabled, false)
  assert.equal(label.textContent, 'Show replies (4)')
  assert.equal(attributes.has('aria-busy'), false)

  await showReplies()
  assert.deepEqual(
    fetchPage.mock.calls.map(({ arguments: [, cursor] }) => cursor),
    [null, 'next', 'next'],
  )
  assert.deepEqual(shown(), ['oldest', 'older', 'newer', 'newest'])
  assert.equal(toggle.removed, true)
})

test('a reply posted before the replies are opened is counted, and shown once after opening them', async (t) => {
  const { showReplies, post, count, label, shown, toggle } = setup(
    t,
    byCursor(
      new Map([
        // Newest first; someone else replied after the post.
        [
          null,
          page(
            [
              reply('theirs', '2026-12-04T10:00:00+00:00'),
              reply('mine', '2026-12-03T10:00:00+00:00'),
              reply('r2', '2026-12-02T12:00:00+00:00'),
            ],
            'c2',
          ),
        ],
        ['c2', page([reply('r1', '2026-12-02T10:00:00+00:00')])],
      ]),
    ),
  )

  await post(reply('mine', '2026-12-03T10:00:00+00:00'))
  assert.equal(count(), '3')
  assert.equal(label.textContent, 'Show replies (3)')
  assert.deepEqual(shown(), ['mine'])

  await showReplies()
  assert.deepEqual(shown(), ['r1', 'r2', 'mine', 'theirs'])
  assert.equal(toggle.removed, true)
})

test('a reply posted while the replies are loading is counted and shown once, in order', async (t) => {
  // Same second as the post: the id decides, as in the API's order (ids are UUIDs).
  const earlier = '1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed'
  const mine = '6ec0bd7f-11c0-43da-975e-2a8ad9ebae0b'
  const later = 'e3a3c1a8-2d8e-4b6a-8f3e-5d1c9b7a6f40'
  const firstPage = Promise.withResolvers()
  const secondPage = Promise.withResolvers()
  const { showReplies, post, count, label, shown, toggle } = setup(
    t,
    byCursor(
      new Map([
        [null, firstPage.promise],
        ['c2', secondPage.promise],
      ]),
    ),
  )

  const loading = showReplies()
  await post(reply(mine, '2026-12-03T10:00:00+00:00'))
  assert.equal(count(), '3')
  assert.equal(label.textContent, 'Loading replies…')
  assert.deepEqual(shown(), [mine])

  firstPage.resolve(
    page(
      [
        reply(later, '2026-12-03T10:00:00+00:00'),
        reply(mine, '2026-12-03T10:00:00+00:00'),
        reply(earlier, '2026-12-03T10:00:00+00:00'),
      ],
      'c2',
    ),
  )
  await new Promise(setImmediate)
  assert.deepEqual(shown(), [earlier, mine, later])

  secondPage.resolve(
    page([reply('r2', '2026-12-02T12:00:00+00:00'), reply('r1', '2026-12-02T10:00:00+00:00')]),
  )
  await loading
  assert.deepEqual(shown(), ['r1', 'r2', earlier, mine, later])
  assert.equal(toggle.removed, true)
})

test('a reply loaded with the others before its post answered is shown once', async (t) => {
  const mine = reply('mine', '2026-12-03T10:00:00+00:00')
  const { showReplies, post, shown } = setup(
    t,
    byCursor(new Map([[null, page([mine, reply('r1', '2026-12-02T10:00:00+00:00')])]])),
    1,
  )
  const answered = Promise.withResolvers()
  const posting = post(mine, answered.promise)

  await showReplies()
  assert.deepEqual(shown(), ['r1', 'mine'])

  answered.resolve()
  await posting
  assert.deepEqual(shown(), ['r1', 'mine'])
})

test('a reply posted before opening the replies stays counted after a failed page and the retry shows it once', async (t) => {
  const { showReplies, post, count, label, shown, toggle } = setup(
    t,
    inOrder(
      page(
        [reply('mine', '2026-12-03T10:00:00+00:00'), reply('r2', '2026-12-02T12:00:00+00:00')],
        'c2',
      ),
      null,
      page([reply('r1', '2026-12-02T10:00:00+00:00')]),
    ),
  )

  await post(reply('mine', '2026-12-03T10:00:00+00:00'))
  await showReplies()
  assert.equal(toggle.removed, false)
  assert.equal(count(), '3')
  assert.equal(label.textContent, 'Show replies (3)')
  assert.deepEqual(shown(), ['r2', 'mine'])

  await showReplies()
  assert.deepEqual(shown(), ['r1', 'r2', 'mine'])
  assert.equal(toggle.removed, true)
})

test('a reply posted while loading is counted in the label restored after a failed page', async (t) => {
  const firstPage = Promise.withResolvers()
  const { showReplies, post, fetchPage, count, label, attributes, shown, toggle } = setup(
    t,
    inOrder(firstPage.promise, null, page([reply('r1', '2026-12-02T10:00:00+00:00')])),
  )

  const loading = showReplies()
  await post(reply('mine', '2026-12-03T10:00:00+00:00'))
  assert.equal(count(), '3')
  assert.equal(label.textContent, 'Loading replies…')
  assert.equal(attributes.get('aria-busy'), 'true')

  firstPage.resolve(
    page(
      [reply('mine', '2026-12-03T10:00:00+00:00'), reply('r2', '2026-12-02T12:00:00+00:00')],
      'c2',
    ),
  )
  await loading
  assert.equal(label.textContent, 'Show replies (3)')
  assert.equal(attributes.has('aria-busy'), false)
  assert.equal(toggle.removed, false)
  assert.equal(toggle.disabled, false)
  assert.deepEqual(shown(), ['r2', 'mine'])

  await showReplies()
  assert.deepEqual(
    fetchPage.mock.calls.map(({ arguments: [, cursor] }) => cursor),
    [null, 'c2', 'c2'],
  )
  assert.deepEqual(shown(), ['r1', 'r2', 'mine'])
  assert.equal(toggle.removed, true)
  assert.equal(attributes.has('aria-busy'), false)
})

test('a reply posted to opened replies goes to the end', async (t) => {
  const { showReplies, post, shown, toggle } = setup(
    t,
    byCursor(new Map([[null, page([reply('r1', '2026-12-02T10:00:00+00:00')])]])),
    1,
  )
  await showReplies()
  assert.equal(toggle.removed, true)

  await post(reply('mine', '2026-12-03T10:00:00+00:00'))
  assert.deepEqual(shown(), ['r1', 'mine'])
})

// Just enough DOM for render() and button(): elements, text nodes, attributes and the selectors used.
function createElement(tagName) {
  const attributes = new Map()
  const el = {
    tagName,
    childNodes: [],
    dataset: dataset(),
    className: '',
    classList: { add: (name) => (el.className = `${el.className} ${name}`.trim()) },
    setAttribute: (name, value) => attributes.set(name, String(value)),
    getAttribute: (name) => attributes.get(name) ?? null,
    hasAttribute: (name) => attributes.has(name),
    get attributeNames() {
      return [...attributes.keys()]
    },
    get children() {
      return el.childNodes.filter((child) => child.tagName)
    },
    get textContent() {
      return el.childNodes.map((child) => child.textContent).join('')
    },
    set textContent(value) {
      el.childNodes = [{ textContent: String(value) }]
    },
    append(...items) {
      for (const item of items) el.insertBefore(item, null)
    },
    insertBefore(item, ref) {
      const child = typeof item === 'string' ? { textContent: item } : item
      const index = ref === null ? el.childNodes.length : el.childNodes.indexOf(ref)
      if (index === -1) throw new Error('The reference node is not a child of this node.')
      el.childNodes.splice(index, 0, child)
    },
    descendants() {
      return el.children.flatMap((child) => [child, ...child.descendants()])
    },
    querySelector(selector) {
      const action = selector.match(/^\[data-comment-action="(\w+)"\]$/)
      const className = selector.match(/^\.([\w-]+)$/)
      if (!action && !className) throw new Error(`Unsupported selector: ${selector}`)
      return (
        el
          .descendants()
          .find((child) =>
            action
              ? child.dataset.commentAction === action[1]
              : child.className.split(' ').includes(className[1]),
          ) ?? null
      )
    },
  }
  return el
}

test('counting a posted reply changes only the count in the replies label', async () => {
  const controller = new CommentsController()
  Object.assign(controller, {
    commentsUrlValue: '/api/comments',
    listUrlValue: '/api/docs/pages/tutorials/jump/comments',
    profileUrlValue: '/app/user/__USER_ID__',
    currentUserIdValue: 'me',
    isLoggedInValue: true,
    element: { dataset: translations, querySelector: () => ({ after() {} }) },
    inputTarget: { value: 'mine' },
    emptyTarget: {},
    cancelTarget: {},
    formTarget: {},
  })
  context.document = { createElement }
  const comment = controller.render({
    id: 'thread',
    message: 'jump tip',
    created_at: '2026-12-01T10:00:00+00:00',
    reply_count: 2,
    user: { id: 'u1', username: 'someone' },
  })
  const replies = comment.querySelector('.docs-comments__replies')
  context.document.querySelector = () => replies
  const toggle = replies.querySelector('[data-comment-action="replies"]')
  const [icon, label] = toggle.children
  const markup = () => ({
    type: toggle.type,
    className: toggle.className,
    title: toggle.title,
    attributes: toggle.attributeNames,
    icon: [icon.className, icon.textContent, icon.getAttribute('aria-hidden')],
    label: label.className,
    nodes: toggle.childNodes.length,
  })
  const before = markup()
  assert.equal(toggle.dataset.replyCount, '2')
  assert.equal(label.textContent, 'Show replies (2)')

  controller.parentId = 'thread'
  context.fetch = async () => ({
    status: 201,
    json: async () => ({
      id: 'mine',
      parent_id: 'thread',
      message: 'mine',
      created_at: '2026-12-03T10:00:00+00:00',
      user: { id: 'me', username: 'me' },
    }),
  })
  await controller.sendComment()

  assert.equal(toggle.dataset.replyCount, '3')
  assert.equal(label.textContent, 'Show replies (3)')
  assert.deepEqual(toggle.children, [icon, label])
  assert.deepEqual(markup(), before)
  assert.deepEqual(before.icon, ['material-icons', 'forum', 'true'])
  assert.equal(before.label, 'docs-comments__replies-label')
  assert.deepEqual(
    replies.children.map((el) => el.dataset.commentAction ?? el.dataset.commentId),
    ['replies', 'mine'],
  )
})

test('concurrent deleteComment calls for the same id send only one DELETE request', async () => {
  const controller = new CommentsController()
  controller.commentsUrlValue = '/api/docs/comments'
  controller.element = { dataset: { transDeleted: 'Deleted', transError: 'Error' } }

  const pendingDelete = Promise.withResolvers()
  let deleteCalls = 0
  context.fetch = () => {
    deleteCalls++
    return pendingDelete.promise
  }

  const textEl = createElement('div', { className: 'comment-text' })
  const commentEl = createElement('div')
  commentEl.querySelector = () => textEl
  commentEl.querySelectorAll = () => []

  const first = controller.deleteComment('c-1', commentEl)
  const second = controller.deleteComment('c-1', commentEl)

  assert.equal(deleteCalls, 1)

  pendingDelete.resolve({ ok: true })
  await Promise.all([first, second])
  assert.equal(textEl.textContent, 'Deleted')
})

test('deleted top-level docs comments omit the reply button while active ones keep it', () => {
  const controller = new CommentsController()
  Object.assign(controller, {
    currentUserIdValue: 'viewer',
    isAdminValue: false,
    profileUrlValue: '/app/user/__USER_ID__',
    defaultAvatarUrlValue: '/avatar.webp',
    element: {
      dataset: {
        ...translations,
        transReply: 'Reply',
        transReport: 'Report',
        transDelete: 'Delete',
        transDeleted: '**Deleted**',
      },
    },
  })

  const active = controller.render({
    id: 'c-active',
    parent_id: null,
    is_deleted: false,
    message: 'hello',
    reply_count: 0,
    created_at: '2026-12-01T10:00:00Z',
    user: { id: 'author', username: 'Author' },
  })
  const deleted = controller.render({
    id: 'c-deleted',
    parent_id: null,
    is_deleted: true,
    message: null,
    reply_count: 0,
    created_at: '2026-12-01T10:00:00Z',
    user: { id: 'author', username: 'Author' },
  })
  const nestedReply = controller.render({
    id: 'c-reply',
    parent_id: 'c-active',
    is_deleted: false,
    message: 'reply',
    reply_count: 0,
    created_at: '2026-12-02T10:00:00Z',
    user: { id: 'author', username: 'Author' },
  })

  assert.ok(active.querySelector('[data-comment-action="reply"]'))
  assert.equal(deleted.querySelector('[data-comment-action="reply"]'), null)
  assert.equal(nestedReply.querySelector('[data-comment-action="reply"]'), null)
})

test('deleteComment removes the reply button and resets an active reply', async () => {
  const titleAfter = []
  const controller = new CommentsController()
  Object.assign(controller, {
    commentsUrlValue: '/api/docs/comments',
    parentId: 'c-1',
    cancelTarget: { hidden: false },
    formTarget: { id: 'form' },
    element: {
      dataset: { transDeleted: '**Deleted**', transError: 'Error' },
      querySelector: () => ({ after: (el) => titleAfter.push(el) }),
    },
  })

  context.fetch = async () => ({ ok: true })

  let removedReply = false
  let removedDelete = false
  const textEl = createElement('div', { className: 'comment-text' })
  const commentEl = {
    querySelector: () => textEl,
    querySelectorAll: () => [
      {
        dataset: { commentAction: 'reply' },
        remove() {
          removedReply = true
        },
      },
      {
        dataset: { commentAction: 'delete' },
        remove() {
          removedDelete = true
        },
      },
    ],
  }

  await controller.deleteComment('c-1', commentEl)

  assert.equal(removedReply, true)
  assert.equal(removedDelete, true)
  assert.equal(controller.parentId, null)
  assert.equal(controller.cancelTarget.hidden, true)
  assert.deepEqual(titleAfter, [controller.formTarget])
})
