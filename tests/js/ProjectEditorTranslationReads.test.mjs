import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../Layout/TopBar') {
      return {
        url: `data:text/javascript,${encodeURIComponent(
          'export function showCustomTopBarTitle() {} export function showDefaultTopBarTitle() {}',
        )}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    const path = /^\.\.\/(Api|Security|Components)\//.test(specifier)
      ? `${specifier}.js`
      : specifier
    return { ...next(path, context), format: 'module' }
  },
})
const { ProjectEditorTextFieldModel } = await import(
  '../../assets/Project/ProjectEditorTextFieldModel.js'
)
const { ProjectEditorNavigation } = await import('../../assets/Project/ProjectEditorNavigation.js')
hooks.deregister()

function makeField(t) {
  globalThis.document = { getElementById: () => ({ dataset: {} }) }
  t.after(() => {
    delete globalThis.document
  })
  const field = new ProjectEditorTextFieldModel(1, 'description', true, 'Original')
  field.setOnError(() => {})
  field.setOnTextChanged(t.mock.fn())
  field.setOnEnabled(() => {})
  field.setOnLoading(() => {})
  const reads = t.mock.method(field.customTranslationApi, 'getCustomTranslation', () => {})
  return { field, reads }
}

test('reopening for another translation ignores the previous successful response', (t) => {
  const { field, reads } = makeField(t)
  field.fetchText('fr')
  field.fetchText('de')

  reads.mock.calls[0].arguments[2]('French')
  assert.equal(field.loading, true)
  assert.equal(field.enabled, false)

  reads.mock.calls[1].arguments[2]('German')
  assert.equal(field.text, 'German')
  assert.equal(field.lastSavedText, 'German')
  assert.equal(field.loading, false)
  assert.equal(field.enabled, true)
})

test('an outdated failed translation read does not erase a newer draft', (t) => {
  const { field, reads } = makeField(t)
  field.fetchText('fr')
  field.fetchText('fr')
  reads.mock.calls[1].arguments[2]('French')
  field.fillText('Edited French')
  reads.mock.calls[0].arguments[3](new Error('Offline'))

  assert.equal(field.text, 'Edited French')
  assert.equal(field.lastSavedText, 'French')
  assert.equal(field.areChangesSaved(), false)
})

test('opening the default editor clears the spinner and ignores pending translations', (t) => {
  const { field, reads } = makeField(t)
  field.fetchText('fr')
  field.fetchText('default')
  assert.equal(field.loading, false)
  assert.equal(field.enabled, true)

  reads.mock.calls[0].arguments[2]('French')
  assert.equal(field.text, 'Original')
  assert.equal(field.lastSavedText, 'Original')
})

test('the current failed read still enables the empty translation field', (t) => {
  const { field, reads } = makeField(t)
  field.fetchText('fr')
  reads.mock.calls[0].arguments[3](new Error('Offline'))

  assert.equal(field.text, '')
  assert.equal(field.lastSavedText, '')
  assert.equal(field.loading, false)
  assert.equal(field.enabled, true)
})

test('navigation still loads translations when the languages request fails', async (t) => {
  t.mock.method(console, 'error', () => {})
  const navList = { innerHTML: '', contains: () => false, querySelectorAll: () => [] }
  const elements = {
    'js-api-routing': { dataset: { languages: '/languages', baseUrl: '' } },
    'add-translation-button': { addEventListener() {} },
    'navigation-language-list': navList,
  }
  const prevDoc = globalThis.document
  const prevFetch = globalThis.fetch
  globalThis.document = {
    body: { style: {} },
    readyState: 'complete',
    getElementById: (id) => elements[id] ?? null,
    addEventListener() {},
  }
  globalThis.fetch = async (url) => {
    if (String(url) === '/languages') {
      return { ok: false, status: 500, json: async () => ({ error: 'boom' }) }
    }
    return { ok: true, json: async () => ['fr'] }
  }
  t.after(() => {
    globalThis.document = prevDoc
    globalThis.fetch = prevFetch
  })

  const nav = new ProjectEditorNavigation(
    { dataset: { transEditTranslation: 'Edit %language%' } },
    '1',
    { show() {}, hide() {} },
  )
  await new Promise((resolve) => setTimeout(resolve, 10))

  assert.deepEqual(nav.languages, {})
  assert.match(navList.innerHTML, /data-value="fr"/)
})
