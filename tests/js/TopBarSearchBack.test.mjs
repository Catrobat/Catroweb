import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(new URL('../../assets/Layout/TopBar.js', import.meta.url), 'utf8')
  .replace(/^import .*$/gm, '')
  .replace(/^export /gm, '')

const ORIGIN = 'https://share.catrob.at'

function makeBrowser() {
  const storage = new Map()
  const sessionStorage = {
    getItem: (key) => storage.get(key) ?? null,
    setItem: (key, value) => storage.set(key, value),
    removeItem: (key) => storage.delete(key),
  }

  // Each call is a page load in the same tab: a fresh module, the same session storage.
  return function load(path) {
    const elements = new Map()
    let focusedSelector
    const querySelector = (selector) => {
      if (['.mdc-top-app-bar', '#top-app-bar__options-menu'].includes(selector)) return null
      if (!elements.has(selector)) {
        const listeners = {}
        elements.set(selector, {
          dataset: {},
          style: {},
          value: '',
          addEventListener: (type, listener) => {
            listeners[type] = listener
          },
          click: () => listeners.click(),
          dispatch: (type, event = {}) => listeners[type]?.(event),
          focus() {
            focusedSelector = selector
          },
          getAttribute: () => '/app/',
        })
      }
      return elements.get(selector)
    }
    const url = new URL(path, ORIGIN)
    const location = { href: url.href, pathname: url.pathname, search: url.search, origin: ORIGIN }
    const history = {
      length: 5,
      wentBack: 0,
      back() {
        this.wentBack++
      },
      pushState() {},
    }
    const windowListeners = new Map()
    runInNewContext(source, {
      document: { querySelector, querySelectorAll: () => [] },
      sessionStorage,
      URL,
      URLSearchParams,
      window: {
        location,
        history,
        addEventListener: (type, listener) => windowListeners.set(type, listener),
      },
    })
    return {
      location,
      history,
      get focusedSelector() {
        return focusedSelector
      },
      popState: (state) => windowListeners.get('popstate')({ state }),
      searchInput: querySelector('#top-app-bar__search-input'),
      openSearch: () => querySelector('#top-app-bar__btn-search').click(),
      searchBack: () => querySelector('#top-app-bar__btn-search-back').click(),
    }
  }
}

test('the search back arrow returns to the page the search was started on', () => {
  const load = makeBrowser()
  load('/app/project/1').openSearch()
  load('/app/search/first')
  const page = load('/app/search/second')

  page.searchBack()

  assert.equal(page.location.href, `${ORIGIN}/app/project/1`)
  assert.equal(page.history.wentBack, 0)
})

test('the search back arrow forgets the start of an earlier search', () => {
  const load = makeBrowser()
  load('/app/project/1').openSearch()
  load('/app/search/first')
  load('/app/project/2')
  const page = load('/app/search/tag')

  page.searchBack()

  assert.equal(page.location.href, `${ORIGIN}/app/search/tag`)
  assert.equal(page.history.wentBack, 1)
})

test('Escape clears the search input, then closes the search bar and restores focus', () => {
  const load = makeBrowser()
  const page = load('/app/project/1')
  page.openSearch()

  page.searchInput.value = 'cats'
  page.searchInput.dispatch('keydown', { key: 'Escape', preventDefault() {} })
  assert.equal(page.searchInput.value, '')
  assert.equal(page.history.wentBack, 0)
  assert.equal(page.focusedSelector, '#top-app-bar__search-input')

  page.searchInput.dispatch('keydown', { key: 'Escape', preventDefault() {} })
  assert.equal(page.history.wentBack, 1)
  page.popState(null)
  assert.equal(page.focusedSelector, '#top-app-bar__btn-search')
})

test('Escape leaves search alone during input method composition', () => {
  const page = makeBrowser()('/app/project/1')
  page.openSearch()
  const escapeWhileComposing = {
    key: 'Escape',
    isComposing: true,
    preventDefault: () => assert.fail('Escape must reach the input method'),
  }

  page.searchInput.value = 'cats'
  page.searchInput.dispatch('keydown', escapeWhileComposing)
  assert.equal(page.searchInput.value, 'cats')

  page.searchInput.value = ''
  page.searchInput.dispatch('keydown', escapeWhileComposing)
  assert.equal(page.history.wentBack, 0)
  assert.equal(page.focusedSelector, '#top-app-bar__search-input')
})
