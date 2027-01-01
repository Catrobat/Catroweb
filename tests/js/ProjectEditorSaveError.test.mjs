import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const snackbars = []

const modules = new Map([
  ['../Api/AcceptLanguage', 'export default class { get() { return "en" } }'],
  [
    '../Api/CustomTranslationApi',
    'export class CustomTranslationApi { getCustomTranslationLanguages() { return Promise.resolve([]) } }',
  ],
  ['../Api/ResponseHelper', 'export function extractFieldErrors(j) { return j?.errors ?? {} }'],
  [
    '../Layout/Snackbar',
    'export const SnackbarDuration = { error: 5000 }; export function showSnackbar(...args) { globalThis.__snackbars.push(args); }',
  ],
  ['../Security/AccountStateErrorHandler', 'export async function handleAccountState403() {}'],
])

globalThis.__snackbars = snackbars

registerHooks({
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

globalThis.document = {
  getElementById(id) {
    if (id === 'js-api-routing') return { dataset: { baseUrl: '' } }
    if (id === 'edit-text-ui') return { dataset: { transError: 'Save failed' } }
    return null
  },
}

const { ProjectEditorModel } = await import('../../assets/Project/ProjectEditorModel.js')

test('ProjectEditorModel.save shows error snackbar on 500 response and network failure', async () => {
  snackbars.length = 0
  const model = new ProjectEditorModel(
    'proj-1',
    [{ collectChanges: () => ({ name: 'New Name' }) }],
    {},
  )
  model.selectedLanguage = ''
  model.onReload = () => {}

  globalThis.fetch = async () => ({ ok: false, status: 500 })
  await model.save()

  globalThis.fetch = async () => {
    throw new Error('Network failure')
  }
  await model.save()

  assert.deepEqual(snackbars, [
    ['#share-snackbar', 'Save failed', 5000],
    ['#share-snackbar', 'Save failed', 5000],
  ])
})

test('ProjectEditorModel.save opens the themed login page when the session has ended', async (t) => {
  const getElementById = document.getElementById
  document.getElementById = () => ({ dataset: { baseUrl: '', index: '/luna/' } })
  globalThis.window = { location: {} }
  t.after(() => {
    document.getElementById = getElementById
    delete globalThis.window
  })

  const model = new ProjectEditorModel(
    'proj-1',
    [{ collectChanges: () => ({ name: 'New Name' }) }],
    {},
  )
  model.selectedLanguage = ''
  globalThis.fetch = async () => ({ ok: false, status: 401 })
  await model.save()

  assert.equal(window.location.href, '/luna/login')
})
