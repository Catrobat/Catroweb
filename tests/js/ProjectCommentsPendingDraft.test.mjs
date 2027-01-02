import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(
  new URL('../../assets/Project/ProjectComments.js', import.meta.url),
  'utf8',
)
  .replace(/^import .*\r?\n/gm, '')
  .replace('export function', 'function')

function element(extra = {}) {
  const listeners = {}
  return {
    style: {},
    value: '',
    addEventListener: (type, listener) => {
      listeners[type] = listener
    },
    fire: (type) => listeners[type]?.(),
    click() {
      return this.fire('click')
    },
    ...extra,
  }
}

// The comment form of a project page, with a POST that is answered when the test says so.
function openCommentForm() {
  const draft = new Map()
  let respond
  const input = element()
  const postButton = element()
  const elements = {
    '.js-project-comments': element({
      dataset: { projectId: '1', pathCommentsListUrl: '/api/projects/1/comments' },
    }),
    '#comment-message': input,
    '#comment-post-button': postButton,
    '#comment-cancel-button': element(),
    '#comment-buttons-container': element(),
  }

  runInNewContext(`${source}\nProjectComments({})`, {
    AcceptLanguage: class {
      get() {
        return 'en'
      }
    },
    window: { addEventListener() {} },
    document: {
      addEventListener() {},
      querySelector: (selector) => elements[selector] ?? null,
      querySelectorAll: () => [],
      getElementsByClassName: () => [],
      createElement: () => ({ appendChild() {} }),
      createElementNS: () => ({ setAttribute() {}, appendChild() {} }),
    },
    sessionStorage: {
      getItem: (key) => draft.get(key) ?? null,
      setItem: (key, value) => draft.set(key, value),
      removeItem: (key) => draft.delete(key),
    },
    withDisabledButton: (_button, action) => action(),
    fetch: () =>
      new Promise((resolve) => {
        respond = () => resolve({ ok: true, json: async () => ({ id: 'c1' }) })
      }),
  })

  const type = (text) => {
    input.value = text
    input.fire('input')
  }

  return { input, draft, type, post: () => postButton.click(), answer: () => respond() }
}

test('a posted comment leaves the input and the draft', async () => {
  const form = openCommentForm()
  form.type('First comment')

  const posting = form.post()
  form.answer()
  await posting

  assert.equal(form.input.value, '')
  assert.equal(form.draft.size, 0)
})

test('text typed while a comment is posting stays in the input and the draft', async () => {
  const form = openCommentForm()
  form.type('First comment')

  const posting = form.post()
  form.type('Second comment')
  form.answer()
  await posting

  assert.equal(form.input.value, 'Second comment')
  assert.deepEqual([...form.draft.values()], ['Second comment'])
})
