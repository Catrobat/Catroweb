import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

// Resolve the editor's extensionless API imports as Vite does.
const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../Layout/Snackbar') {
      return {
        url: 'data:text/javascript,export const SnackbarDuration = { error: 5000 }; export function showSnackbar() {}',
        format: 'module',
        shortCircuit: true,
      }
    }
    const path = /^\.\.\/(Api|Security)\//.test(specifier) ? `${specifier}.js` : specifier
    return { ...next(path, context), format: 'module' }
  },
})
const { ProjectEditorModel } = await import('../../assets/Project/ProjectEditorModel.js')
const fieldModule = await import('../../assets/Project/ProjectEditorTextFieldModel.js')
const { ProjectEditorTextFieldModel } = fieldModule
hooks.deregister()

function makeEditor(t) {
  globalThis.document = {
    readyState: 'loading',
    addEventListener() {},
    getElementById: () => ({ dataset: {} }),
  }
  t.after(() => {
    delete globalThis.document
  })
  const field = new ProjectEditorTextFieldModel(1, 'name', true, 'Hallo')
  field.setOnError(() => {})
  field.setOnTextChanged(() => {})
  const editor = new ProjectEditorModel(1, [field])
  editor.translationPollDelay = 1
  editor.setOnButtonEnabled(() => {})
  editor.setLanguage('en')
  const failed = t.mock.fn()
  editor.setOnMachineTranslationFailed(failed)
  return { editor, field, failed }
}

// In production the first request of a language pair is answered 202 (empty body) while the translation job runs.
test('the machine translation prefill waits for a translation that is still running', async (t) => {
  const { editor, field, failed } = makeEditor(t)
  let answers = 0
  const requests = t.mock.method(globalThis, 'fetch', async () =>
    ++answers < 3
      ? new Response(null, { status: 202, headers: { 'Retry-After': '2' } })
      : Response.json({ translated_title: 'Hello' }),
  )
  await editor.prefillWithMachineTranslation()

  assert.equal(failed.mock.callCount(), 0)
  assert.equal(requests.mock.callCount(), 3)
  assert.equal(field.text, 'Hello')
})

test('another language picked while waiting cancels the prefill, also after switching back', async (t) => {
  const { editor, field, failed } = makeEditor(t)
  editor.translationPollDelay = 20
  let answers = 0
  const requests = t.mock.method(globalThis, 'fetch', async () =>
    ++answers === 1
      ? new Response(null, { status: 202 })
      : Response.json({ translated_title: 'Hello' }),
  )
  const prefill = editor.prefillWithMachineTranslation()
  editor.setLanguage('fr')
  editor.setLanguage('en')
  const draft = field.text
  await prefill

  assert.equal(requests.mock.callCount(), 1)
  assert.equal(field.text, draft)
  assert.equal(failed.mock.callCount(), 0)
})

test('typing while the translation is running cancels the prefill', async (t) => {
  const { editor, field, failed } = makeEditor(t)
  editor.translationPollDelay = 20
  let answers = 0
  const requests = t.mock.method(globalThis, 'fetch', async () =>
    ++answers === 1
      ? new Response(null, { status: 202 })
      : Response.json({ translated_title: 'Hello' }),
  )
  const prefill = editor.prefillWithMachineTranslation()
  field.setText('Mein Titel')
  editor.onInput()
  await prefill

  assert.equal(requests.mock.callCount(), 1)
  assert.equal(field.text, 'Mein Titel')
  assert.equal(failed.mock.callCount(), 0)
})
