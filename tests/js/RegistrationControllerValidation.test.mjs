import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const snackbarCalls = []
const validationCalls = []

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '@hotwired/stimulus') {
      return { url: 'data:text/javascript,export class Controller {}', shortCircuit: true }
    }
    if (specifier === '../../Api/AcceptLanguage') {
      return { url: 'data:text/javascript,export default class {}', shortCircuit: true }
    }
    if (specifier === '../../Components/TextField') {
      return {
        url: `data:text/javascript,export function showValidationMessage(msg, id) { globalThis.__validationCalls.push({ msg, id }) }`,
        shortCircuit: true,
      }
    }
    if (specifier === '../../Layout/Snackbar') {
      return {
        url: `data:text/javascript,export const SnackbarDuration = { error: 'error' }; export function showSnackbar(sel, msg, dur) { globalThis.__snackbarCalls.push({ sel, msg, dur }) }`,
        shortCircuit: true,
      }
    }
    if (specifier === '../../Security/CaptchaWidget') {
      return {
        url: 'data:text/javascript,export function initCaptchaWidget() {}',
        shortCircuit: true,
      }
    }
    if (specifier === '../../Security/LoginTokenHandler') {
      return { url: 'data:text/javascript,export class LoginTokenHandler {}', shortCircuit: true }
    }
    if (specifier.startsWith('.') && !specifier.endsWith('.js')) {
      return next(`${specifier}.js`, context)
    }
    return next(specifier, context)
  },
})

globalThis.__snackbarCalls = snackbarCalls
globalThis.__validationCalls = validationCalls

const { default: RegistrationController } = await import(
  '../../assets/controllers/security/registration_controller.js'
)
hooks.deregister()

test('handleValidationError shows field errors for valid 422 JSON', () => {
  snackbarCalls.length = 0
  validationCalls.length = 0

  const controller = new RegistrationController()
  controller.errorMessageValue = 'Something went wrong'

  controller.handleValidationError(
    JSON.stringify({
      error: { details: [{ field: 'email', message: 'Invalid email' }] },
    }),
  )

  assert.equal(snackbarCalls.length, 0)
  assert.deepEqual(
    validationCalls.find((c) => c.id === 'email'),
    { id: 'email', msg: 'Invalid email' },
  )
})

test('handleValidationError falls back to error snackbar on malformed 422 JSON', () => {
  snackbarCalls.length = 0
  validationCalls.length = 0

  const controller = new RegistrationController()
  controller.errorMessageValue = 'Something went wrong'

  controller.handleValidationError('<html>502 Bad Gateway</html>')

  assert.equal(validationCalls.length, 0)
  assert.deepEqual(snackbarCalls, [
    { sel: '#share-snackbar', msg: 'Something went wrong', dur: 'error' },
  ])
})
