import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'
import { ProjectCredits } from '../../assets/Project/ProjectCredits.js'
import { ProjectDescription } from '../../assets/Project/ProjectDescription.js'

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

const TEXT = 'How to play:\n\nArrows move.\nSpace jumps.'

// As in the browser: the innerText setter turns newlines into <br>, textContent keeps them as
// plain text, which the page renders as a single space.
function createElement() {
  let html = ''
  return {
    dataset: { visitorLocale: 'en', languages: '/languages' },
    style: {},
    classList: { add() {}, remove() {} },
    addEventListener() {},
    setAttribute() {},
    offsetHeight: 100,
    set textContent(value) {
      html = String(value ?? '')
    },
    set innerText(value) {
      html = String(value).replaceAll('\n', '<br>')
    },
    get renderedText() {
      return html.replaceAll('\n', ' ').replaceAll('<br>', '\n')
    },
  }
}

function createDocument(t) {
  const elements = new Map()
  const element = (id) => {
    if (!elements.has(id)) elements.set(id, createElement())
    return elements.get(id)
  }
  globalThis.document = { getElementById: element }
  t.after(() => delete globalThis.document)
  t.mock.method(globalThis, 'fetch', async () => Response.json({}))
  return element
}

test('custom description and credits translations keep their line breaks', async (t) => {
  const element = createDocument(t)
  const api = {
    getCustomTranslationForLocale: (_id, _locale, onSuccess) => onSuccess(TEXT),
  }

  ProjectDescription(1, 'de', 'More', 'Less', false, api)
  ProjectCredits(1, 'de', false, api)

  assert.equal(element('description').renderedText, TEXT)
  assert.equal(element('credits').renderedText, TEXT)
})

test('machine translated description and credits keep their line breaks', async (t) => {
  const element = createDocument(t)
  const translator = new TranslateProject('%sourceLanguage% to %targetLanguage%', 1, true, true)
  t.mock.method(translator, 'setTranslationCredit', () => {})

  translator.setTranslatedProjectData({
    target_language: 'de',
    translated_title: 'Title',
    translated_description: TEXT,
    translated_credit: TEXT,
  })
  await setImmediate()

  assert.equal(element('description-translation').renderedText, TEXT)
  assert.equal(element('credits-translation').renderedText, TEXT)
})

test('a text the API leaves out of the translation stays empty', async (t) => {
  const element = createDocument(t)
  const translator = new TranslateProject('%sourceLanguage% to %targetLanguage%', 1, true, true)
  t.mock.method(translator, 'setTranslationCredit', () => {})

  // A description of only whitespace is not translated, so the response has no field for it
  translator.setTranslatedProjectData({ target_language: 'de', translated_title: 'Title' })

  assert.equal(element('description-translation').renderedText, '')
  assert.equal(element('credits-translation').renderedText, '')
})
