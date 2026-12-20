import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

// Resolve the editor's extensionless API imports as Vite does.
const hooks = registerHooks({
  resolve(specifier, context, next) {
    const path = specifier.startsWith('../Api/') ? `${specifier}.js` : specifier
    return { ...next(path, context), format: 'module' }
  },
})
const { ProjectEditorModel } = await import('../../assets/Project/ProjectEditorModel.js')
const fieldModule = await import('../../assets/Project/ProjectEditorTextFieldModel.js')
const { ProjectEditorTextFieldModel } = fieldModule
hooks.deregister()

// In production the first request of a language pair is answered 202 (empty body) while the translation job runs.
test('the machine translation prefill waits for a translation that is still running', async (t) => {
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

  let answers = 0
  const requests = t.mock.method(globalThis, 'fetch', async () =>
    ++answers < 3
      ? new Response(null, { status: 202, headers: { 'Retry-After': '2' } })
      : Response.json({ translated_title: 'Hello' }),
  )
  editor.prefillWithMachineTranslation()
  await new Promise((resolve) => setTimeout(resolve, 100))

  assert.equal(failed.mock.callCount(), 0)
  assert.equal(requests.mock.callCount(), 3)
  assert.equal(field.text, 'Hello')
})
