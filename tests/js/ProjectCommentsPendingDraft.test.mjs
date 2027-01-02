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
  const timers = new Map()
  let nextTimer = 0
  const elements = {
    '.js-project-comments': element({
      dataset: { projectId: '1', pathCommentsListUrl: '/api/projects/1/comments' },
    }),
    '#comment-message': input,
    '#comment-post-button': postButton,
    '#comment-cancel-button': element(),
    '#comment-buttons-container': element(),
    '#user-comment-wrapper': element({ style: { display: 'flex' } }),
    '#add-comment-button': element(),
    '#add-comment-init-container': element({ style: { display: 'none' } }),
  }

  const document = {
    activeElement: null,
    addEventListener() {},
    querySelector: (selector) => elements[selector] ?? null,
    querySelectorAll: () => [],
    getElementsByClassName: () => [],
    createElement: () => ({ appendChild() {} }),
    createElementNS: () => ({ setAttribute() {}, appendChild() {} }),
  }

  runInNewContext(`${source}\nProjectComments({})`, {
    AcceptLanguage: class {
      get() {
        return 'en'
      }
    },
    window: { addEventListener() {} },
    document,
    setTimeout(callback) {
      timers.set(++nextTimer, callback)
      return nextTimer
    },
    clearTimeout: (id) => timers.delete(id),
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

  return {
    input,
    draft,
    type,
    post: () => postButton.click(),
    answer: () => respond(),
    buttons: elements['#comment-buttons-container'],
    wrapper: elements['#user-comment-wrapper'],
    addComment: elements['#add-comment-init-container'],
    focus() {
      document.activeElement = input
      input.fire('focus')
    },
    blur(focusSelector) {
      document.activeElement = elements[focusSelector] ?? null
      input.fire('blur')
    },
    runTimers() {
      for (const [id, callback] of timers) {
        timers.delete(id)
        callback()
      }
    },
  }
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

test('refocusing an empty comment before the collapse delay keeps its composer open', () => {
  const form = openCommentForm()
  form.focus()
  form.blur()
  form.focus()
  form.runTimers()

  assert.equal(form.buttons.style.display, 'flex')
  assert.equal(form.input.style.height, '100px')
  assert.equal(form.wrapper.style.display, 'flex')
})

test('a draft populated during the blur delay stays visible', () => {
  const form = openCommentForm()
  form.focus()
  form.blur()
  form.type('A new draft')
  form.runTimers()

  assert.equal(form.input.value, 'A new draft')
  assert.equal(form.buttons.style.display, 'flex')
  assert.equal(form.wrapper.style.display, 'flex')
  assert.deepEqual([...form.draft.values()], ['A new draft'])
})

test('an empty unfocused comment still collapses and restores the add comment action', () => {
  const form = openCommentForm()
  form.focus()
  form.blur()
  form.runTimers()

  assert.equal(form.buttons.style.display, 'none')
  assert.equal(form.input.style.height, '40px')
  assert.equal(form.wrapper.style.display, 'none')
  assert.equal(form.addComment.style.display, 'block')
})

for (const button of ['#comment-post-button', '#comment-cancel-button']) {
  test(`moving focus to ${button} keeps the comment actions visible`, () => {
    const form = openCommentForm()
    form.focus()
    form.blur(button)
    form.runTimers()

    assert.equal(form.buttons.style.display, 'flex')
    assert.equal(form.wrapper.style.display, 'flex')
  })
}
