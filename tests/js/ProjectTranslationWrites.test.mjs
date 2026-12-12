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
const { ProjectEditorTextFieldModel } = await import(
  '../../assets/Project/ProjectEditorTextFieldModel.js'
)
hooks.deregister()

for (const method of ['PUT', 'DELETE']) {
  test(`${method} keeps the translation open on partial failure and closes after retry`, async (t) => {
    globalThis.document = {
      readyState: 'loading',
      addEventListener() {},
      getElementById: () => ({ dataset: { transError: 'Please retry' } }),
    }
    t.after(() => {
      delete globalThis.document
    })
    const fields = ['name', 'description'].map((key) => {
      const field = new ProjectEditorTextFieldModel(1, key, true, 'Original')
      field.setOnError(() => {})
      field.setText('Draft')
      return field
    })
    const editor = new ProjectEditorModel(1, fields)
    editor.setLanguage('fr')
    const close = t.mock.fn()
    editor.setOnClose(close)
    let retry = false
    const requests = t.mock.method(globalThis, 'fetch', async (url) => {
      if (!retry && url.endsWith('/description/fr')) {
        if (method === 'DELETE') throw new TypeError('Offline')
        return new Response(null, { status: 422 })
      }
      return new Response(null, { status: 204 })
    })
    const write = () =>
      method === 'PUT' ? editor.save() : editor.deleteTranslationResult({ isDenied: true })
    await write()
    assert.equal(requests.mock.calls[0].arguments[1].method, method)
    assert.equal(close.mock.callCount(), 0)
    assert.equal(fields[0].error, '')
    assert.equal(fields[1].error, 'Please retry')
    assert.equal(fields[1].text, 'Draft')

    retry = true
    await write()
    assert.equal(requests.mock.callCount(), method === 'PUT' ? 3 : 4)
    assert.equal(fields[1].error, '')
    assert.equal(close.mock.callCount(), 1)
  })
}
