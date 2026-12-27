import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const snackbars = []
const validationMessages = []

const modules = new Map([
  [
    '../../Api/ResponseHelper',
    'export function extractFieldErrors(obj) { return obj?.errors ?? {} }',
  ],
  ['../../Components/AjaxController', 'export class AjaxController {}'],
  [
    '../../Components/TextField',
    'export function showValidationMessage(msg, id) { globalThis.__validations.push([msg, id]); }',
  ],
  [
    '../../Layout/Snackbar',
    'export const SnackbarDuration = { error: 5000 }; export function showSnackbar(...args) { globalThis.__snackbars.push(args); }',
  ],
  ['../../Security/CaptchaWidget', 'export async function initCaptchaWidget() { return null }'],
])

globalThis.__snackbars = snackbars
globalThis.__validations = validationMessages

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

const { default: ResetPasswordController } = await import(
  '../../assets/controllers/security/reset-password_controller.js'
)

test('requestPasswordResetEmail uses translated errorMessageValue on network error', async () => {
  snackbars.length = 0
  validationMessages.length = 0
  globalThis.document = {
    getElementById: () => ({ value: 'user@example.org' }),
  }

  const controller = new ResetPasswordController()
  controller.apiPathValue = '/api/reset'
  controller.errorMessageValue = 'Translated error'
  controller.fetchPost = async () => {
    throw new Error('Offline')
  }

  await controller.requestPasswordResetEmail()

  assert.deepEqual(validationMessages, [['', 'email']])
  assert.deepEqual(snackbars, [['#share-snackbar', 'Translated error', 5000]])
})

test('requestPasswordResetEmail clears prior email error before showing snackbar on 422 fallback', async () => {
  snackbars.length = 0
  validationMessages.length = 0
  globalThis.document = {
    getElementById: () => ({ value: 'user@example.org' }),
  }

  const controller = new ResetPasswordController()
  controller.apiPathValue = '/api/reset'
  controller.errorMessageValue = 'Translated error'
  controller.fetchPost = async () => ({
    status: 422,
    text: async () => JSON.stringify({ errors: { email: 'Invalid email' } }),
  })
  await controller.requestPasswordResetEmail()

  controller.fetchPost = async () => ({
    status: 422,
    text: async () => '<html>Bad Gateway</html>',
  })
  await controller.requestPasswordResetEmail()

  assert.deepEqual(validationMessages, [
    ['Invalid email', 'email'],
    ['', 'email'],
  ])
  assert.deepEqual(snackbars, [['#share-snackbar', 'Translated error', 5000]])
})
