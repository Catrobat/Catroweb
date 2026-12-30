import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(
  new URL('../../assets/Project/ProjectComments.js', import.meta.url),
  'utf8',
)
  .replace(/^import .*\r?\n/gm, '')
  .replaceAll("await import('sweetalert2')", 'sweetalert')
  .replace('export function', 'function')

function makeElement(tagName = 'div') {
  const classes = new Set()
  const children = []
  const attributes = new Map()
  let parent = null
  const el = {
    tagName: tagName.toUpperCase(),
    id: '',
    style: {},
    dataset: {},
    children,
    classList: {
      add: (...names) => {
        for (const n of names) classes.add(n)
      },
      contains: (name) => classes.has(name),
    },
    set className(value) {
      classes.clear()
      for (const name of String(value).split(/\s+/).filter(Boolean)) classes.add(name)
    },
    get className() {
      return [...classes].join(' ')
    },
    setAttribute: (name, value) => attributes.set(name, String(value)),
    getAttribute: (name) => attributes.get(name) ?? null,
    cloneNode: () => makeElement(tagName),
    appendChild(child) {
      if (child.tagName === 'FRAGMENT') {
        for (const item of child.children) {
          item.parent = el
          children.push(item)
        }
        child.children.length = 0
        return child
      }
      child.parent = el
      children.push(child)
      return child
    },
    replaceChildren() {
      children.length = 0
    },
    remove() {
      this.removed = true
      if (parent) {
        const idx = parent.children.indexOf(el)
        if (idx >= 0) parent.children.splice(idx, 1)
      }
    },
    set parent(value) {
      parent = value
    },
    closest: () => null,
    querySelector(selector) {
      return el.querySelectorAll(selector)[0] ?? null
    },
    querySelectorAll(selector) {
      const results = []
      const match = (node) =>
        selector.startsWith('.')
          ? node.classList.contains(selector.slice(1))
          : selector.startsWith('#')
            ? node.id === selector.slice(1)
            : false
      const walk = (node) => {
        for (const child of node.children) {
          if (match(child)) results.push(child)
          walk(child)
        }
      }
      walk(el)
      return results
    },
  }
  return el
}

function loadCommentsPage({ comments = [], parentCommentDataset = null, fetchHandler } = {}) {
  const wrapper = makeElement('div')
  wrapper.id = 'comments-wrapper'
  const parentContainerEl = parentCommentDataset
    ? Object.assign(makeElement('div'), { dataset: parentCommentDataset })
    : null
  const addReplyFab = Object.assign(makeElement('md-fab'), { className: 'add-reply-button' })
  const userCommentWrapper = Object.assign(makeElement('div'), { id: 'user-comment-wrapper' })
  const projectComments = Object.assign(makeElement('div'), {
    dataset: {
      pathCommentsListUrl: '/api/projects/1/comments',
      pathCommentsBaseUrl: '/api/comments',
      currentUserId: 'u1',
      isLoggedIn: 'true',
      isAdmin: 'false',
      transReply: 'Reply',
      transDeletedComment: '**Deleted**',
    },
  })

  const clickListeners = []
  let swalConfirm = false
  const context = {
    URLSearchParams,
    CSS: { escape: (s) => s },
    createPictureElement: () => makeElement('picture'),
    getPageLocales: () => ['en'],
    withDisabledButton: (_btn, fn) => fn(),
    handleAccountState403: () => {},
    sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} },
    sweetalert: {
      default: {
        fire: () => Promise.resolve({ value: swalConfirm }),
      },
    },
    window: {
      addEventListener() {},
      getSelection: () => ({ toString: () => '' }),
    },
    document: {
      addEventListener: (event, cb) => {
        if (event === 'click') clickListeners.push(cb)
      },
      createElement: makeElement,
      createElementNS: (_ns, tag) => makeElement(tag),
      createDocumentFragment: () => makeElement('fragment'),
      getElementById: () => null,
      getElementsByClassName: () => [],
      querySelector(selector) {
        if (selector === '.js-project-comments') return projectComments
        if (selector === '#comments-wrapper') return wrapper
        if (selector === '.js-project-parentComment') return parentContainerEl
        if (selector === '.add-reply-button') return addReplyFab
        if (selector === '#user-comment-wrapper') return userCommentWrapper
        if (selector === `#${wrapper.children[0]?.id}`) return wrapper.children[0]
        return null
      },
      querySelectorAll(selector) {
        if (selector === '#comments-wrapper .comment-reply-action') {
          return wrapper.querySelectorAll('.comment-reply-action')
        }
        return []
      },
    },
    fetch:
      fetchHandler ??
      (async () => ({
        ok: true,
        json: async () => ({ data: comments, has_more: false, next_cursor: null }),
      })),
    location: { reload() {} },
    console,
  }

  runInNewContext(`${source}\nProjectComments({})`, context)

  return {
    wrapper,
    addReplyFab,
    userCommentWrapper,
    parentContainerEl,
    triggerClick: (target) => {
      for (const cb of clickListeners) cb({ target, stopPropagation() {} })
    },
    confirmDeleteNext: () => {
      swalConfirm = true
    },
  }
}

const settle = async () => {
  await new Promise(setImmediate)
  await new Promise(setImmediate)
}

test('deleted project comments omit the reply button while keeping reply count', async () => {
  const { wrapper } = loadCommentsPage({
    comments: [
      {
        id: 'c-active',
        message: 'hi',
        reply_count: 1,
        is_deleted: false,
        created_at: '2026-12-01T10:00:00Z',
        user: { id: 'u2', username: 'Bob' },
      },
      {
        id: 'c-deleted',
        message: null,
        reply_count: 2,
        is_deleted: true,
        created_at: '2026-12-01T11:00:00Z',
        user: { id: 'u2', username: 'Bob' },
      },
    ],
  })

  await settle()

  const [active, deleted] = wrapper.children
  assert.ok(active.querySelector('.comment-reply-button'))
  assert.equal(deleted.querySelector('.comment-reply-button'), null)
  assert.ok(deleted.querySelector('.comment-replies-count'))
})

test('replies on a deleted parent detail page omit the reply button', async () => {
  const { wrapper } = loadCommentsPage({
    parentCommentDataset: { parentCommentId: 'c-parent', canReply: 'false' },
    comments: [
      {
        id: 'c-reply',
        message: 'existing reply',
        reply_count: 0,
        is_deleted: false,
        created_at: '2026-12-01T10:00:00Z',
        user: { id: 'u2', username: 'Bob' },
      },
    ],
  })

  await settle()

  const [replyEl] = wrapper.children
  assert.equal(replyEl.querySelector('.comment-reply-button'), null)
})

test('live delete removes reply button while keeping reply count', async () => {
  let deleteCalled = false
  const { wrapper, triggerClick, confirmDeleteNext } = loadCommentsPage({
    fetchHandler: async (_url, options = {}) => {
      if (options.method === 'DELETE') {
        deleteCalled = true
        return { ok: true, status: 204 }
      }
      return {
        ok: true,
        json: async () => ({
          data: [
            {
              id: 'c-1',
              message: 'mine',
              reply_count: 1,
              is_deleted: false,
              created_at: '2026-12-01T10:00:00Z',
              user: { id: 'u1', username: 'Me' },
            },
          ],
          has_more: false,
          next_cursor: null,
        }),
      }
    },
  })

  await settle()

  const commentEl = wrapper.children[0]
  const deleteBtn = commentEl.querySelector('.comment-delete-button')
  deleteBtn.closest = (selector) =>
    selector === '.comment-delete-button'
      ? deleteBtn
      : selector === '.single-comment, .single-reply'
        ? commentEl
        : null

  confirmDeleteNext()
  triggerClick(deleteBtn)
  await settle()

  assert.equal(deleteCalled, true)
  assert.equal(commentEl.querySelector('.comment-reply-button'), null)
  assert.ok(commentEl.querySelector('.comment-replies-count'))
})

test('live delete on a detail page removes both icon and FAB reply buttons', async () => {
  let deleteCalled = false
  const { wrapper, addReplyFab, parentContainerEl, triggerClick, confirmDeleteNext } =
    loadCommentsPage({
      parentCommentDataset: { parentCommentId: 'c-1', canReply: 'true' },
      fetchHandler: async (_url, options = {}) => {
        if (options.method === 'DELETE') {
          deleteCalled = true
          return { ok: true, status: 204 }
        }
        return {
          ok: true,
          json: async () => ({
            data: [
              {
                id: 'c-1',
                message: 'mine',
                reply_count: 0,
                is_deleted: false,
                created_at: '2026-12-01T10:00:00Z',
                user: { id: 'u1', username: 'Me' },
              },
            ],
            has_more: false,
            next_cursor: null,
          }),
        }
      },
    })

  await settle()

  const commentEl = wrapper.children[0]
  commentEl.closest = (selector) => (selector === '#parent-comment-container' ? {} : null)
  const deleteBtn = commentEl.querySelector('.comment-delete-button')
  deleteBtn.closest = (selector) =>
    selector === '.comment-delete-button'
      ? deleteBtn
      : selector === '.single-comment, .single-reply'
        ? commentEl
        : null

  confirmDeleteNext()
  triggerClick(deleteBtn)
  await settle()

  assert.equal(deleteCalled, true)
  assert.equal(commentEl.querySelector('.comment-reply-button'), null)
  assert.equal(addReplyFab.removed, true)
  assert.equal(parentContainerEl.dataset.canReply, 'false')
})
