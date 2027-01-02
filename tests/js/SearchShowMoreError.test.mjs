import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    const stubs = {
      './Search.css': '',
      '../Components/HtmlEscape':
        'export const escapeAttr = String; export const escapeHtml = String',
      '../Layout/ImageVariants':
        'export const createPictureElement = () => globalThis.document.createElement("picture")',
      '../Layout/Snackbar':
        'export const SnackbarDuration = {error: 1}; export const showSnackbar = (...args) => globalThis.searchSnackbar(...args); export function replaceSnackbar() {}',
      '../Layout/TopBar':
        'export function controlTopBarSearchClearButton() {} export function showTopBarSearch() {}',
    }
    if (specifier in stubs)
      return {
        url: `data:text/javascript,${encodeURIComponent(stubs[specifier])}`,
        format: 'module',
        shortCircuit: true,
      }
    return next(specifier, context)
  },
})

class FakeElement {
  constructor() {
    this.children = []
    this.listeners = {}
    this.dataset = {}
    this.style = {}
    this.className = ''
  }

  get classList() {
    const names = () => this.className.split(' ').filter(Boolean)
    const set = (list) => (this.className = list.join(' '))
    return {
      contains: (name) => names().includes(name),
      add: (name) => set([...new Set([...names(), name])]),
      remove: (name) => set(names().filter((other) => other !== name)),
      toggle: (name, on) => (on ? this.classList.add(name) : this.classList.remove(name)),
    }
  }

  set innerHTML(_value) {
    this.children = []
  }

  appendChild(child) {
    this.children = [...this.children.filter((other) => other !== child), child]
    return child
  }

  append(...children) {
    for (const child of children) this.appendChild(child)
  }

  replaceChildren() {
    this.children = []
  }

  addEventListener(type, listener) {
    this.listeners[type] = listener
  }

  setAttribute() {}

  remove() {}

  querySelector(selector) {
    const matches = (element) =>
      selector.startsWith('#')
        ? element.id === selector.slice(1)
        : element.classList.contains(selector.slice(1))
    for (const child of this.children) {
      const match = matches(child) ? child : child.querySelector(selector)
      if (match) return match
    }
    return null
  }
}

let renderSearchPage
globalThis.document = {
  addEventListener: (_type, listener) => (renderSearchPage = listener),
}
await import('../../assets/Search/SearchPage.js')
hooks.deregister()
delete globalThis.document

const json = (status, body) => ({ ok: status < 400, status, json: async () => body })
const projects = (count) =>
  Array.from({ length: count }, (_, i) => ({ name: `Project ${i}`, project_url: '' }))
const settle = () => new Promise((resolve) => setImmediate(resolve))

for (const [name, failure] of [
  ['is rate limited', async () => json(429, [])],
  [
    'cannot connect',
    async () => {
      throw new TypeError('Failed to fetch')
    },
  ],
]) {
  test(`"Show more" reports a request that ${name} and can be retried`, async (t) => {
    const container = new FakeElement()
    container.dataset = { query: 'cat', transError: 'Something went wrong' }
    globalThis.document = {
      getElementById: () => container,
      querySelector: () => null,
      createElement: () => new FakeElement(),
    }
    const messages = []
    globalThis.searchSnackbar = (...args) => messages.push(args)
    t.after(() => {
      delete globalThis.document
      delete globalThis.searchSnackbar
    })

    let showMore = failure
    const requests = []
    t.mock.method(globalThis, 'fetch', async (url) => {
      if (url.includes('cursor=')) {
        requests.push(url)
        return showMore()
      }
      return json(
        200,
        url.includes('type=all') ? { projects: projects(30), projects_total: 31 } : {},
      )
    })
    t.mock.method(console, 'error', () => {})

    renderSearchPage()
    await settle()

    const section = container.querySelector('#search-projects')
    const button = section.querySelector('.search-section__title__show-more')
    const items = section.querySelector('.search-section__items')
    const click = async () => {
      button.listeners.click({ preventDefault() {} })
      await settle()
    }

    await click()
    assert.deepEqual(messages, [['#share-snackbar', 'Something went wrong', 1]])
    assert.equal(items.children.length, 30)
    assert.equal(button.classList.contains('d-none'), false)
    assert.equal(button.style.opacity, '')

    showMore = async () => json(200, { projects: projects(1), projects_total: 31 })
    await click()
    assert.equal(requests[1], requests[0])
    assert.equal(items.children.length, 31)
    assert.equal(messages.length, 1)
  })
}

for (const [type, path] of [
  ['users', 'user'],
  ['studios', 'studio'],
]) {
  test(`${path} cards keep the current theme, also after "Show more"`, async (t) => {
    const container = new FakeElement()
    container.dataset = { query: 'cat', theme: 'luna', baseUrl: '/index.php' }
    globalThis.document = {
      getElementById: () => container,
      querySelector: () => null,
      createElement: () => new FakeElement(),
    }
    t.after(() => delete globalThis.document)

    const results = (from, count) => Array.from({ length: count }, (_, i) => ({ id: from + i }))
    t.mock.method(globalThis, 'fetch', async (url) => {
      if (url.includes('cursor=')) return json(200, { [type]: results(30, 1) })
      return json(200, url.includes('type=all') ? { [type]: results(0, 30) } : {})
    })

    renderSearchPage()
    await settle()

    const section = container.querySelector(`#search-${type}`)
    section.querySelector('.search-section__title__show-more').listeners.click({
      preventDefault() {},
    })
    await settle()

    assert.deepEqual(
      section.querySelector('.search-section__items').children.map((card) => card.href),
      Array.from({ length: 31 }, (_, id) => `/index.php/luna/${path}/${id}`),
    )
  })
}

function searchWithPendingDocs(t, results) {
  const container = new FakeElement()
  container.dataset = { query: 'cat' }
  globalThis.document = {
    getElementById: () => container,
    querySelector: () => null,
    createElement: () => new FakeElement(),
  }
  t.after(() => delete globalThis.document)
  const docs = Promise.withResolvers()
  t.mock.method(globalThis, 'fetch', async (url) => {
    if (url.includes('/api/docs/search')) return docs.promise
    return json(200, url.includes('type=all') ? results : {})
  })
  renderSearchPage()
  return { container, docs }
}

test('project results are available while documentation is still loading', async (t) => {
  const { container, docs } = searchWithPendingDocs(t, {
    projects: projects(30),
    projects_total: 31,
  })
  await settle()

  const section = container.querySelector('#search-projects')
  assert.equal(section.classList.contains('d-none'), false)
  assert.equal(section.querySelector('.search-section__items').children.length, 30)
  assert.equal(
    typeof section.querySelector('.search-section__title__show-more').listeners.click,
    'function',
  )

  const append = t.mock.method(container, 'appendChild')
  docs.resolve(json(200, { guides: [{ title: 'Guide', path: 'guide', locale: 'en' }] }))
  await settle()

  assert.equal(container.querySelector('#search-docs').classList.contains('d-none'), false)
  assert.equal(
    append.mock.calls.some(({ arguments: args }) => args[0] === section),
    false,
  )
})

test('the empty summary waits for the documentation search to settle', async (t) => {
  const { container, docs } = searchWithPendingDocs(t, {})
  await settle()
  assert.equal(container.querySelector('#search-empty-summary'), null)

  docs.resolve(json(200, {}))
  await settle()
  assert.equal(container.querySelector('#search-empty-summary').textContent, 'No results for “cat”')
})
