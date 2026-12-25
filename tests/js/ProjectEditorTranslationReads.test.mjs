import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    const path = /^\.\.\/(Api|Security)\//.test(specifier) ? `${specifier}.js` : specifier
    return { ...next(path, context), format: 'module' }
  },
})
const { ProjectEditorTextFieldModel } = await import(
  '../../assets/Project/ProjectEditorTextFieldModel.js'
)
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
