import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const modules = new Map([
  ['../Api/AcceptLanguage', 'export default class { get() { return "en" } }'],
  [
    '../Api/CustomTranslationApi',
    'export class CustomTranslationApi { getCustomTranslationLanguages() { return Promise.resolve(["de"]) } }',
  ],
  ['../Api/ResponseHelper', 'export function extractFieldErrors() { return {} }'],
  ['../Layout/Snackbar', 'export const SnackbarDuration = {}; export function showSnackbar() {}'],
  ['../Security/AccountStateErrorHandler', 'export async function handleAccountState403() {}'],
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
    return next(specifier, context)
  },
})
const { ProjectEditorModel } = await import('../../assets/Project/ProjectEditorModel.js')
hooks.deregister()

async function makeModel(t) {
  globalThis.document = { getElementById: () => ({ dataset: { baseUrl: '' } }) }
  t.after(() => {
    delete globalThis.document
  })
  const model = new ProjectEditorModel(
    '1',
    [],
    Promise.resolve({ de: 'German', fr: 'French', ast: 'Asturian', 'pt-BR': 'Portuguese' }),
  )
  const onLanguageList = t.mock.fn()
  model.setOnLanguageList(onLanguageList)
  await new Promise((resolve) => setImmediate(resolve))
  return { model, onLanguageList }
}

const offered = (onLanguageList) => Object.keys(onLanguageList.mock.calls.at(-1).arguments[0])

test('a deleted translation is offered again and an added one no longer', async (t) => {
  const { model, onLanguageList } = await makeModel(t)
  assert.deepEqual(offered(onLanguageList), ['fr', 'pt-BR'])

  model.setDefinedLanguages([])
  assert.deepEqual(offered(onLanguageList), ['de', 'fr', 'pt-BR'])

  model.setDefinedLanguages(['fr'])
  assert.deepEqual(offered(onLanguageList), ['de', 'pt-BR'])
})

test('the list is not rebuilt, which resets the selection, when nothing changed', async (t) => {
  const { model, onLanguageList } = await makeModel(t)
  model.setDefinedLanguages(['de'])

  assert.equal(onLanguageList.mock.callCount(), 1)
})
