import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../Layout/Snackbar') {
      return {
        url: 'data:text/javascript,export const SnackbarDuration = {}; export function showSnackbar() {}',
        format: 'module',
        shortCircuit: true,
      }
    }
    return { ...next(specifier, context), format: 'module' }
  },
})
const { Translation } = await import('../../assets/Translate/Translation.js')
hooks.deregister()

for (const [visitorLocale, appLanguage, expected] of [
  ['lv', 'en', 'lv'],
  ['lv_LV', 'en', 'lv-LV'],
  ['zh_TW', 'zh_TW', 'zh-TW'],
  ['kab', 'kab_KAB', 'en'],
]) {
  test(`a ${visitorLocale} visitor of the ${appLanguage} UI gets translations to ${expected}`, (t) => {
    globalThis.document = {
      getElementById: (id) =>
        id === 'app-language' ? { dataset: { appLanguage, visitorLocale } } : null,
    }
    t.after(() => {
      delete globalThis.document
    })
    t.mock.method(globalThis, 'fetch', async () => Response.json({}))

    assert.equal(new Translation('%sourceLanguage% %targetLanguage%').targetLanguage, expected)
  })
}
