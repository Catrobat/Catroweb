import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(
  new URL('../../assets/Project/ProjectComments.js', import.meta.url),
  'utf8',
)
  .replace(/^import .*\n/gm, '')
  .replace('export function', 'function')

const PROJECT_PAGE = '/app/project/1'
const COMMENT_PAGE = '/app/project/comment/c1'

// Enough of an element for closest() with the tag and class selectors of the click handlers.
function element(tagName, classes = [], parent = null, dataset = {}) {
  return {
    tagName,
    dataset,
    closest(selectors) {
      const matches = selectors
        .split(',')
        .map((selector) => selector.trim())
        .some((selector) =>
          selector.startsWith('.')
            ? classes.includes(selector.slice(1))
            : selector.toUpperCase() === tagName,
        )
      return matches ? this : (parent?.closest(selectors) ?? null)
    },
  }
}

const comment = element('DIV', ['single-comment'], null, { pathProjectComment: COMMENT_PAGE })
const text = element('P', [], comment)
const usernameLink = element('A', ['usr-name'], comment)
const username = element('SPAN', [], usernameLink)
const avatar = element('IMG', [], element('PICTURE', [], element('A', [], comment)))

// Returns where the page ends up after a click on the target.
function click(target, selectedText = '') {
  const listeners = []
  const location = { href: PROJECT_PAGE }
  const context = {
    location,
    window: { addEventListener() {}, getSelection: () => ({ toString: () => selectedText }) },
    document: {
      addEventListener: (type, listener) => type === 'click' && listeners.push(listener),
      querySelector: () => null,
      querySelectorAll: () => [],
      getElementsByClassName: () => [],
      createElement: () => ({ appendChild() {} }),
      createElementNS: () => ({ setAttribute() {}, appendChild() {} }),
    },
    sessionStorage: { getItem: () => null },
  }
  runInNewContext(`${source}\nProjectComments({})`, context)
  for (const listener of listeners) listener({ target, stopPropagation() {} })
  return location.href
}

test('a click on the comment text opens the comment', () => {
  assert.equal(click(text), COMMENT_PAGE)
})

test('a click inside the username or avatar link is left to the link', () => {
  assert.equal(click(username), PROJECT_PAGE)
  assert.equal(click(avatar), PROJECT_PAGE)
})

test('selecting comment text does not open the comment', () => {
  assert.equal(click(text, 'some words'), PROJECT_PAGE)
})
