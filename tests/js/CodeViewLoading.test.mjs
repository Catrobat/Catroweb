import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { registerHooks } from 'node:module'
import test from 'node:test'

// Resolve Vite-only imports and isolate the separate translation controls in Node.
const modules = new Map([
  ['./CodeViewInline.css', ''],
  [
    './CodeViewCategories.json',
    `export default ${readFileSync(new URL('../../assets/Project/CodeViewCategories.json', import.meta.url), 'utf8')}`,
  ],
  [
    './CodeViewTranslation',
    'export function bindCodeViewTranslation(container, panel, key, reload) { panel.reload = reload }',
  ],
  [
    './CodeViewComparison',
    "export function bindCodeViewComparison() {}\nexport const changeBadge = () => ''\nexport const changeBefore = () => ''\nexport const changeClass = () => ''",
  ],
])
const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (modules.has(specifier)) {
      return {
        url: `data:text/javascript,${encodeURIComponent(modules.get(specifier))}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    const path = specifier === '../Components/HtmlEscape' ? `${specifier}.js` : specifier
    return { ...next(path, context), format: 'module' }
  },
})

let initialize
globalThis.document = {
  createElement: () => ({
    textContent: '',
    get innerHTML() {
      return this.textContent
    },
  }),
  addEventListener(event, callback) {
    assert.equal(event, 'DOMContentLoaded')
    initialize = callback
  },
}
await import('../../assets/Project/CodeViewInline.js')
delete globalThis.document
hooks.deregister()

function createView(t, fetch) {
  const codeUrl = '/api/projects/1/code'
  const panelEvents = new Map()
  const buttonEvents = new Map()
  const classes = new Set(['d-none'])
  const chevron = { textContent: 'expand_more' }
  const panel = {
    innerHTML: '',
    classList: {
      contains: (name) => classes.has(name),
      add: (name) => classes.add(name),
      remove: (name) => classes.delete(name),
    },
    addEventListener: (event, callback) => panelEvents.set(event, callback),
  }
  const elements = {
    'code-view-inline': { dataset: { codeUrl } },
    'code-view-panel': panel,
    'code-view-toggle': {
      addEventListener: (event, callback) => buttonEvents.set(event, callback),
      querySelector: () => chevron,
      setAttribute(name, value) {
        this[name] = value
      },
    },
  }
  const retryButton = {
    closest: (selector) => (selector === '.cv-retry-btn' ? retryButton : null),
  }
  elements['code-view-toggle'].focus = function () {
    document.activeElement = this
  }
  globalThis.document = { getElementById: (id) => elements[id] }
  globalThis.window = { fetch: t.mock.fn(fetch) }
  t.after(() => {
    delete globalThis.document
    delete globalThis.window
  })

  initialize()
  const click = (target) => panelEvents.get('click')({ currentTarget: panel, target })
  return {
    chevron,
    panel,
    click,
    toggleButton: elements['code-view-toggle'],
    fetch: globalThis.window.fetch,
    toggle: () => buttonEvents.get('click')(),
    retryButton,
    retry: () => click(retryButton),
  }
}

function success() {
  return Response.json({ scenes: [] })
}

test('Code View links each object tab to its own named panel', async (t) => {
  const sprite = { name: 'Cat', looks: [{ name: 'Costume' }], sounds: [{ name: 'Meow' }] }
  const group = { ...sprite, is_group: true, children: [sprite] }
  const view = createView(t, async () =>
    Response.json({ scenes: [{ objects: [group, sprite] }, { objects: [sprite] }] }),
  )

  await view.toggle()

  const { innerHTML } = view.panel
  const tabs = [
    ...innerHTML.matchAll(
      /role="tab" id="([^"]+)" aria-controls="([^"]+)" aria-selected="(true|false)" tabindex="(0|-1)"/g,
    ),
  ]
  assert.equal(tabs.length, 12)
  assert.equal(new Set(tabs.map(([, tabId]) => tabId)).size, 12)
  assert.equal(new Set(tabs.map(([, , panelId]) => panelId)).size, 12)
  assert.equal(tabs.filter(([, , , selected]) => selected === 'true').length, 4)
  for (const [, tabId, panelId, selected, tabIndex] of tabs) {
    assert.equal(tabIndex, selected === 'true' ? '0' : '-1')
    assert.ok(innerHTML.includes(`role="tabpanel" id="${panelId}" aria-labelledby="${tabId}"`))
  }
})

test('the Code View toggle changes aria-expanded but not the arrow icon', async (t) => {
  const view = createView(t, async () => success())

  await view.toggle()
  assert.equal(view.toggleButton['aria-expanded'], 'true')
  assert.equal(view.chevron.textContent, 'expand_more')
  await view.toggle()
  assert.equal(view.toggleButton['aria-expanded'], 'false')
  assert.equal(view.chevron.textContent, 'expand_more')
})

test('reopening the code view during loading reuses the pending request', async (t) => {
  const { promise, resolve } = Promise.withResolvers()
  const view = createView(t, () => promise)

  const firstOpen = view.toggle()
  await view.toggle()
  const secondOpen = view.toggle()
  assert.equal(view.fetch.mock.callCount(), 1)
  resolve(success())
  await Promise.all([firstOpen, secondOpen])

  assert.match(view.panel.innerHTML, /This project has no code/)
  await view.toggle()
  await view.toggle()
  assert.equal(view.fetch.mock.callCount(), 1)
})

test('a successful keyboard retry keeps focus on the toggle and retains the loaded view', async (t) => {
  const responses = [new Response(null, { status: 503 }), success()]
  const view = createView(t, async () => responses.shift())

  await view.toggle()
  assert.match(view.panel.innerHTML, /Try again/)
  document.activeElement = view.retryButton
  const pending = view.retry()
  assert.equal(document.activeElement, view.toggleButton)
  await pending
  assert.match(view.panel.innerHTML, /This project has no code/)
  assert.equal(document.activeElement, view.toggleButton)

  await view.toggle()
  await view.toggle()
  assert.equal(view.fetch.mock.callCount(), 2)
  assert.match(view.panel.innerHTML, /This project has no code/)
})

for (const movedFocus of [false, true]) {
  const behavior = movedFocus
    ? 'leaves focus where the user moved it'
    : 'focuses the replacement button'
  test(`a failed retry ${behavior}`, async (t) => {
    const { promise, resolve } = Promise.withResolvers()
    const failure = () => new Response(null, { status: 503 })
    const responses = [failure(), promise]
    const view = createView(t, async () => responses.shift())
    const replacement = {
      focus() {
        document.activeElement = this
      },
    }
    view.panel.querySelector = (selector) => (selector === '.cv-retry-btn' ? replacement : null)

    await view.toggle()
    document.activeElement = view.retryButton
    const pending = view.retry()
    const nextControl = {}
    if (movedFocus) document.activeElement = nextControl
    resolve(failure())
    await pending

    assert.match(view.panel.innerHTML, /Try again/)
    assert.equal(document.activeElement, movedFocus ? nextControl : replacement)
  })
}

test('a failed translation-triggered reload can be retried by reopening', async (t) => {
  const responses = [success(), new Response(null, { status: 503 }), success()]
  const view = createView(t, async () => responses.shift())

  await view.toggle()
  await view.panel.reload()
  assert.match(view.panel.innerHTML, /Try again/)
  await view.toggle()
  await view.toggle()

  assert.equal(view.fetch.mock.callCount(), 3)
  assert.match(view.panel.innerHTML, /This project has no code/)
})

test('a permanent unavailable response does not cause another request on reopening', async (t) => {
  const view = createView(t, async () => new Response(null, { status: 422 }))

  await view.toggle()
  assert.match(view.panel.innerHTML, /code can&#39;t be shown/)
  await view.toggle()
  await view.toggle()
  assert.equal(view.fetch.mock.callCount(), 1)
})

for (const declarationHidden of [false, true]) {
  const target = declarationHidden ? 'Code View toggle' : 'originating declaration'
  test(`clearing highlighted uses returns focus to the ${target}`, async (t) => {
    const view = createView(t, async () => success())
    await view.toggle()
    globalThis.CSS = { escape: (value) => value }
    t.after(() => delete globalThis.CSS)

    const status = { hidden: true, querySelector: () => ({ textContent: '' }) }
    const duplicate = { textContent: 'v02', classList: { add() {} }, focus: t.mock.fn() }
    const declaration = {
      dataset: { cvDeclKey: 'name-1' },
      classList: { add() {} },
      closest: (selector) => (selector === '.cv-decl-chip' ? declaration : null),
      focus() {
        if (!declarationHidden) document.activeElement = this
      },
    }
    const clearButton = {
      closest: (selector) => (selector === '.cv-uses__clear' ? clearButton : null),
    }
    view.panel.querySelector = (selector) => (selector === '.cv-uses' ? status : null)
    view.panel.querySelectorAll = (selector) =>
      selector.startsWith('.cv-decl-chip[data-') ? [duplicate, declaration] : []

    view.click(declaration)
    assert.equal(status.hidden, false)
    document.activeElement = clearButton
    view.click(clearButton)

    assert.equal(status.hidden, true)
    assert.equal(document.activeElement, declarationHidden ? view.toggleButton : declaration)
    assert.equal(duplicate.focus.mock.callCount(), 0)
  })
}
