import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

// Resolve extensionless imports and the stylesheet as Vite does.
const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === './Snackbar.css') {
      return { url: 'data:text/javascript,', format: 'module', shortCircuit: true }
    }
    const path = ['./Translation', '../Layout/Snackbar'].includes(specifier)
      ? `${specifier}.js`
      : specifier
    return { ...next(path, context), format: 'module' }
  },
})
const { TranslateComments } = await import('../../assets/Translate/TranslateComments.js')
hooks.deregister()

async function makeTranslator(t, containerSelector = '#comments-wrapper') {
  const elements = new Map()
  function element(id) {
    if (!elements.has(id)) {
      elements.set(id, {
        id,
        style: { display: 'none' },
        dataset: { appLanguage: 'en', visitorLocale: 'en', languages: '/languages' },
        textContent: '',
        setAttribute(name, value) {
          this[name] = value
        },
        getAttribute(name) {
          return this[name]
        },
      })
    }
    return elements.get(id)
  }
  let click
  globalThis.document = {
    getElementById: element,
    querySelector: (selector) => {
      if (selector === containerSelector) {
        return {
          addEventListener: (_event, callback) => {
            click = callback
          },
        }
      }
      if (selector === '[data-machine-translation-languages-url]') {
        return { dataset: { machineTranslationLanguagesUrl: '/languages' } }
      }
      const source = selector.match(/data-translate-comment-id="translate-comment-(.+)"/)
      if (source) return { dataset: { pathTranslateComment: `/comments/${source[1]}/translation` } }
      return selector.startsWith('#comment-text-translation-') ? element(selector.slice(1)) : null
    },
  }
  t.after(() => {
    delete globalThis.document
  })
  const pending = []
  t.mock.method(globalThis, 'fetch', (url) => {
    if (url === '/languages') return Promise.resolve(Response.json({ en: 'English' }))
    const response = Promise.withResolvers()
    pending.push(response)
    return response.promise
  })
  const translator = new TranslateComments('From %sourceLanguage% to %targetLanguage%')
  await translator.displayLanguagesLoaded
  const refresh = new Map()
  // The byline is unrelated to loading; capture the actual refresh callback for each comment.
  t.mock.method(translator, 'setTranslationCredit', (_data, byline, onRefresh) => {
    const id = byline.before.id.replace('comment-translation-before-languages-', '')
    refresh.set(id, onRefresh)
  })
  const showError = t.mock.method(translator, 'showTranslationFailed', () => {})
  const hide = (id) =>
    click({
      stopPropagation() {},
      target: {
        closest: (selector) =>
          selector === '.remove-comment-translation-button'
            ? element(`remove-comment-translation-button-${id}`)
            : null,
      },
    })
  const press = (className, id) =>
    click?.({
      stopPropagation() {},
      target: {
        closest: (selector) =>
          selector === `.${className}` ? element(`${className}-${id}`) : null,
      },
    })
  return { translator, element, pending, refresh, hide, press, showError }
}

function translated(text, target = 'en') {
  return Response.json({ translation: text, source_language: 'fr', target_language: target })
}

async function openComment(view, id) {
  const result = view.translator.translateComment(`/comments/${id}/translation`, id)
  view.translator.translateCommentUrls[id] = `/comments/${id}/translation`
  view.pending.at(-1).resolve(translated('Original translation'))
  await result
}

test('hiding a comment while translating again stops the spinner and ignores the late success', async (t) => {
  const view = await makeTranslator(t)
  await openComment(view, '1')
  const result = view.refresh.get('1')('fr', 'de')
  const spinner = view.element('comment-translation-loading-spinner-1')
  assert.equal(spinner.style.display, 'block')
  view.hide('1')
  assert.equal(spinner.style.display, 'none')
  view.pending.at(-1).resolve(translated('Late German translation', 'de'))
  await result

  assert.equal(view.element('comment-translation-wrapper-1').style.display, 'none')
  assert.equal(view.element('comment-text-wrapper-1').style.display, 'block')
  assert.equal(view.element('comment-text-translation-1').textContent, 'Original translation')
})

test('a failed request after hiding a comment does not display an error', async (t) => {
  const view = await makeTranslator(t)
  await openComment(view, '1')
  const result = view.refresh.get('1')('fr', 'de')
  view.hide('1')
  view.pending.at(-1).resolve(new Response(null, { status: 500 }))
  await result
  assert.equal(view.showError.mock.callCount(), 0)
  assert.equal(view.element('comment-translation-loading-spinner-1').style.display, 'none')
})

test('the newer translation wins when requests for a comment finish out of order', async (t) => {
  const view = await makeTranslator(t)
  await openComment(view, '1')
  const first = view.refresh.get('1')('fr', 'de')
  const older = view.pending.at(-1)
  const second = view.refresh.get('1')('fr', 'it')
  view.pending.at(-1).resolve(translated('Italian', 'it'))
  await second
  older.resolve(translated('German', 'de'))
  await first
  assert.equal(view.element('comment-text-translation-1').textContent, 'Italian')
})

test('hiding one translated comment does not cancel another comment response', async (t) => {
  const view = await makeTranslator(t)
  await openComment(view, '1')
  const first = view.refresh.get('1')('fr', 'de')
  const older = view.pending.at(-1)
  const second = view.translator.translateComment('/comments/2/translation', '2')
  view.hide('1')
  view.pending.at(-1).resolve(translated('Second comment'))
  await second
  older.resolve(translated('German', 'de'))
  await first

  assert.equal(view.element('comment-translation-wrapper-1').style.display, 'none')
  assert.equal(view.element('comment-translation-wrapper-2').style.display, 'block')
  assert.equal(view.element('comment-text-translation-2').textContent, 'Second comment')
})

test('a current failed refresh still reports the error and keeps the displayed translation', async (t) => {
  const view = await makeTranslator(t)
  await openComment(view, '1')
  const result = view.refresh.get('1')('fr', 'de')
  view.pending.at(-1).resolve(new Response(null, { status: 500 }))
  await result

  assert.equal(view.showError.mock.callCount(), 1)
  assert.equal(view.element('comment-translation-loading-spinner-1').style.display, 'none')
  assert.equal(view.element('comment-translation-wrapper-1').style.display, 'block')
  assert.equal(view.element('comment-text-translation-1').textContent, 'Original translation')
})

// On the page of a single comment, that comment is not part of the list of replies.
test('the comment of a comment page can be translated', async (t) => {
  const view = await makeTranslator(t, '#parent-comment-container')
  const translate = t.mock.method(view.translator, 'translateComment')
  const loadLanguages = t.mock.method(view.translator, 'loadSupportedLanguages')
  view.press('comment-translation-button', '1')
  assert.equal(loadLanguages.mock.callCount(), 1)
  await loadLanguages.mock.calls[0].result
  await new Promise(setImmediate)
  assert.equal(translate.mock.callCount(), 1)

  view.pending[0].resolve(translated('Translated comment'))
  await translate.mock.calls[0].result
  assert.equal(view.element('comment-text-translation-1').textContent, 'Translated comment')
  assert.equal(view.element('comment-translation-wrapper-1').style.display, 'block')
})
