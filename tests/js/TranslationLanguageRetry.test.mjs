import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../Layout/Snackbar')
      return {
        url: 'data:text/javascript,export const SnackbarDuration = {}; export function showSnackbar() {}',
        shortCircuit: true,
      }
    return next(specifier, context)
  },
})

for (const [name, first] of [
  ['empty', []],
  ['malformed', {}],
]) {
  test(`a ${name} language response can recover while concurrent requests remain shared`, async (t) => {
    const { Translation } = await import(`../../assets/Translate/Translation.js?retry=${name}`)
    const pending = Promise.withResolvers()
    let calls = 0
    t.mock.method(globalThis, 'fetch', async () => {
      calls++
      if (calls === 1) {
        await pending.promise
        return Response.json(first)
      }
      return Response.json(['en', 'de'])
    })
    const before = globalThis.document
    globalThis.document = {
      querySelector: () => ({
        dataset: { machineTranslationLanguagesUrl: '/languages/supported' },
      }),
      getElementById: () => ({ dataset: { visitorLocale: 'fr' } }),
    }
    t.after(() => {
      globalThis.document = before
    })
    const a = Object.assign(Object.create(Translation.prototype), { supportedLanguages: [] })
    const b = Object.assign(Object.create(Translation.prototype), { supportedLanguages: [] })
    const loading = [a.loadSupportedLanguages(), b.loadSupportedLanguages()]
    assert.equal(calls, 1)
    pending.resolve()
    await Promise.all(loading)
    assert.equal(a.targetLanguage, 'fr')
    await a.loadSupportedLanguages()
    assert.equal(calls, 2)
    assert.deepEqual(a.supportedLanguages, ['en', 'de'])
    assert.equal(a.targetLanguage, 'en')
    await b.loadSupportedLanguages()
    assert.equal(calls, 2)
    assert.deepEqual(b.supportedLanguages, ['en', 'de'])
  })
}
test.after(() => hooks.deregister())
