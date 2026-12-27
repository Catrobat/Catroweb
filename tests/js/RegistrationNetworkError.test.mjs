import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    const stubs = {
      '../../Api/ResponseHelper': 'export function extractFieldErrors() {}',
      '../../Components/AjaxController': 'export class AjaxController {}',
      '../../Components/TextField': 'export function showValidationMessage() {}',
      '../../Layout/Snackbar':
        'export const SnackbarDuration = {error: 1}; export const showSnackbar = (...args) => globalThis.registrationSnackbar(...args)',
      '../../Security/CaptchaWidget': 'export function initCaptchaWidget() {}',
      '../../Security/LoginTokenHandler': 'export class LoginTokenHandler {}',
    }
    if (stubs[specifier])
      return {
        url: `data:text/javascript,${encodeURIComponent(stubs[specifier])}`,
        shortCircuit: true,
      }
    return next(specifier, context)
  },
})
const { default: Controller } = await import(
  '../../assets/controllers/security/registration_controller.js'
)
hooks.deregister()

test('a failed registration request shows an error and re-enables the button', async (t) => {
  const messages = []
  const button = { disabled: false }
  let spinnerHidden = true
  const spinner = {
    classList: {
      add: () => (spinnerHidden = true),
      remove: () => (spinnerHidden = false),
    },
  }
  const elements = { 'register-btn': button, 'register-btn__spinner': spinner }
  globalThis.document = { getElementById: (id) => elements[id] ?? { value: '' } }
  globalThis.registrationSnackbar = (...args) => messages.push(args)
  t.mock.method(console, 'error', () => {})
  t.after(() => {
    delete globalThis.document
    delete globalThis.registrationSnackbar
  })
  const controller = new Controller()
  controller.fetchPost = async () => {
    throw new TypeError('Failed to fetch')
  }
  await controller.register()
  assert.equal(button.disabled, false)
  assert.equal(spinnerHidden, true)
  assert.equal(messages.length, 1)
})
