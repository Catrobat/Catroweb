import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve: (specifier, context, next) =>
    next(
      ['../Components/HtmlEscape', './CodeViewDiff'].includes(specifier)
        ? `${specifier}.js`
        : specifier,
      context,
    ),
})
const { bindCodeViewComparison, changeBadge, changeBefore } = await import(
  '../../assets/Project/CodeViewComparison.js'
)
hooks.deregister()

const code = (...names) => ({
  scenes: [{ name: 'Scene', objects: names.map((name) => ({ name })) }],
})

// The controls of the template, as each cloneNode() gives new ones
function createControls(codeUrl) {
  const attributes = { 'aria-pressed': 'false' }
  const button = {
    dataset: { codeUrl, projectName: 'Original', projectUrl: '/app/project/1' },
    isConnected: true,
    closest: () => button,
    setAttribute: (name, value) => {
      attributes[name] = value
    },
    focus() {
      document.activeElement = button
    },
    attributes,
  }
  const status = {
    textContent: '',
    replaceChildren(...nodes) {
      this.textContent = nodes.map((node) => node.textContent ?? node).join('')
    },
  }
  return {
    button,
    status,
    dataset: {
      loading: 'Loading',
      error: 'Failed',
      comparedWith: 'Compared with %project%',
      summary: 'New: %added% Changed: %changed% Removed: %removed%',
      none: 'Same',
      added: 'New',
      changed: 'Changed',
      removed: 'Removed',
      before: 'Before: %text%',
    },
    querySelector: () => status,
    querySelectorAll: () => [button],
    addEventListener(_, listener) {
      this.click = () => listener({ target: button })
    },
  }
}

function createView(t, codeUrl, fetch) {
  const view = { shown: [] }
  const template = {
    content: { firstElementChild: { cloneNode: () => createControls(codeUrl) } },
  }
  const container = { querySelector: () => template }
  const panel = {
    prepend: (controls) => {
      view.controls = controls
    },
    querySelectorAll: () => view.controls.querySelectorAll(),
  }
  const show = (shown) => {
    view.shown.push(shown)
    if (view.controls) view.controls.button.isConnected = false
    document.activeElement = null
    bindCodeViewComparison(container, panel, code('Cat', 'Dog'), shown.comparison, show)
  }
  globalThis.document = { createElement: () => ({ textContent: '' }), activeElement: null }
  t.mock.method(globalThis, 'fetch', fetch)
  t.mock.method(console, 'error', () => {})
  t.after(() => delete globalThis.document)
  show(code('Cat', 'Dog'))
  return view
}

test('comparing and going back keep the focus on the button and load the original once', async (t) => {
  const view = createView(t, '/original/1', async () => Response.json(code('Cat')))

  for (const pressed of ['true', 'false', 'true']) {
    view.controls.button.focus()
    await view.controls.click()
    assert.equal(view.controls.button.attributes['aria-pressed'], pressed)
    assert.equal(document.activeElement, view.controls.button)
  }
  assert.equal(
    view.controls.status.textContent,
    'Compared with OriginalNew: 1 Changed: 0 Removed: 0',
  )
  assert.equal(fetch.mock.callCount(), 1)
})

test('does not take the focus back from where the user moved it', async (t) => {
  const view = createView(t, '/original/2', async () => Response.json(code('Cat')))
  await view.controls.click()
  assert.equal(document.activeElement, null)
})

test('a failed load leaves the code as it is and can be tried again', async (t) => {
  const responses = [new Response(null, { status: 503 }), Response.json(code('Cat', 'Dog'))]
  const view = createView(t, '/original/3', async () => responses.shift())

  await view.controls.click()
  assert.equal(view.controls.status.textContent, 'Failed')
  assert.equal(view.shown.length, 1)
  await view.controls.click()
  assert.equal(view.controls.status.textContent, 'Compared with OriginalSame')
})

test('a code view loaded again in the meantime is not replaced', async (t) => {
  const { promise, resolve } = Promise.withResolvers()
  const view = createView(t, '/original/4', () => promise)
  const pending = view.controls.click()
  view.controls.button.isConnected = false
  resolve(Response.json(code('Cat')))
  await pending
  assert.equal(view.shown.length, 1)
})

test('escapes how a brick read in the original', (t) => {
  createView(t, '/original/5', async () => {})
  const item = { change: { kind: 'changed', before: '<img src=x onerror=alert(1)> $&' } }
  assert.equal(
    changeBefore(item),
    '<span class="cv-change-before">Before: &lt;img src=x onerror=alert(1)&gt; $&amp;</span>',
  )
  assert.match(changeBadge(item), />Changed</)
  assert.equal(changeBadge({}) + changeBefore({}), '')
})
