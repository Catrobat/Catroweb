import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const snackbars = []

const modules = new Map([
  ['@hotwired/stimulus', 'export class Controller {}'],
  [
    '../../Components/HtmlEscape',
    'export const escapeHtml = (s) => String(s); export const escapeAttr = (s) => String(s);',
  ],
  ['../../Components/PageLocale', 'export function getPageLocales() { return ["en"] }'],
  [
    '../../Components/PendingButton',
    'export function withDisabledButton(_btn, fn) { return fn() }',
  ],
  ['../../Layout/ImageVariants', 'export function buildPictureHTML() { return "" }'],
  [
    '../../Layout/Snackbar',
    'export const SnackbarDuration = { error: 5000 }; export function showSnackbar(...args) { globalThis.__studioValidationSnackbars.push(args); }',
  ],
  ['../../Studio/AccountStateRefusal.js', 'export function handleStudio403() {}'],
])

globalThis.__studioValidationSnackbars = snackbars

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (modules.has(specifier)) {
      return {
        url: `data:text/javascript,${encodeURIComponent(modules.get(specifier))}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    if (specifier.startsWith('.') && !specifier.endsWith('.js')) {
      return next(`${specifier}.js`, context)
    }
    return next(specifier, context)
  },
})

const { default: StudioCommentController } = await import(
  '../../assets/controllers/studio/comment_controller.js'
)
hooks.deregister()

test('sendComment sends Accept-Language and shows 422 validation message', async (t) => {
  const prevFetch = globalThis.fetch
  const prevDocument = globalThis.document
  let capturedHeaders = null

  globalThis.document = {
    getElementById: (id) => (id === 'app-language' ? { dataset: { appLanguage: 'de-AT' } } : null),
  }
  globalThis.fetch = async (_url, options) => {
    capturedHeaders = options.headers
    return {
      status: 422,
      json: async () => ({
        error: {
          message: 'Validation failed',
          details: [{ field: 'message', message: 'Kommentar enthält unzulässige Wörter.' }],
        },
      }),
    }
  }

  t.after(() => {
    globalThis.fetch = prevFetch
    globalThis.document = prevDocument
    snackbars.length = 0
  })

  const controller = new StudioCommentController()
  controller.postUrlValue = '/api/studios/1/comments'
  controller.element = { dataset: { transPostError: 'Failed to post comment.' } }
  controller.hasMessageInputTarget = true
  controller.messageInputTarget = { value: 'bad comment' }

  await controller.sendComment()

  assert.equal(capturedHeaders['Accept-Language'], 'de-AT')
  assert.deepEqual(snackbars, [['#share-snackbar', 'Kommentar enthält unzulässige Wörter.', 5000]])
})
