import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../Layout/Snackbar') {
      return {
        url: 'data:text/javascript,export const SnackbarDuration = {}; export function showSnackbar() {}',
        format: 'module',
        shortCircuit: true,
      }
    }
    const path = specifier === './Translation' ? './Translation.js' : specifier
    return { ...next(path, context), format: 'module' }
  },
})
const { TranslateProject } = await import('../../assets/Translate/TranslateProject.js')
hooks.deregister()

async function startTranslation(t) {
  const listeners = new Map()
  const elements = new Map()
  function element(id) {
    if (!elements.has(id)) {
      elements.set(id, {
        dataset: { visitorLocale: 'en', languages: '/languages' },
        style: {},
        classList: { add() {}, remove() {} },
        addEventListener: (_event, listener) => listeners.set(id, listener.bind(element(id))),
      })
    }
    return elements.get(id)
  }
  globalThis.document = { getElementById: element }
  t.after(() => delete globalThis.document)
  let first = true
  const requests = t.mock.method(globalThis, 'fetch', async (url) => {
    if (url === '/languages') return Response.json({})
    if (first) {
      first = false
      return new Response(null, { status: 202 })
    }
    return Response.json({ translated_title: 'Translated' })
  })
  const translator = new TranslateProject('%sourceLanguage% to %targetLanguage%', 1, false, false)
  await translator.displayLanguagesLoaded
  requests.mock.resetCalls()
  const apply = t.mock.method(translator, 'setTranslatedProjectData', () => {})
  t.mock.timers.enable({ apis: ['setTimeout'] })
  const pending = translator.translateProject('fr', 'en')
  await setImmediate()
  return {
    translator,
    requests,
    apply,
    pending,
    hide: listeners.get('remove-project-translation-button'),
  }
}

test('hiding a project translation during the retry delay stops polling', async (t) => {
  const { hide, pending, requests, apply } = await startTranslation(t)
  hide()
  t.mock.timers.tick(3000)
  await pending
  assert.equal(requests.mock.callCount(), 1)
  assert.equal(apply.mock.callCount(), 0)
})

test('a newer translation supersedes a scheduled retry', async (t) => {
  const { translator, pending, requests, apply } = await startTranslation(t)
  await translator.translateProject('fr', 'de')
  t.mock.timers.tick(3000)
  await pending
  assert.equal(requests.mock.callCount(), 2)
  assert.equal(apply.mock.callCount(), 1)
})

test('a current translation still retries after an accepted response', async (t) => {
  const { pending, requests, apply } = await startTranslation(t)
  t.mock.timers.tick(3000)
  await pending
  assert.equal(requests.mock.callCount(), 2)
  assert.equal(apply.mock.callCount(), 1)
})
