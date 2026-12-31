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

for (const initialAge of [null, 10, 20]) {
  test(`parent email visibility syncs on connect and pageshow (age ${initialAge})`, (t) => {
    const dateForAge = (age) => `${new Date().getUTCFullYear() - age}-01-01`
    const date = new EventTarget()
    date.value = initialAge === null ? '' : dateForAge(initialAge)
    date.setAttribute = (name, value) => {
      date[name] = value
    }
    date['aria-invalid'] = 'true'
    const section = { style: { display: 'none' } }
    const error = { textContent: 'Invalid date', hidden: false }
    const elements = {
      'date-of-birth': date,
      'parent-email-section': section,
      'date-of-birth-error': error,
    }
    globalThis.document = { getElementById: (id) => elements[id] }
    globalThis.window = new EventTarget()
    const controller = new RegistrationController()
    t.after(() => {
      controller.disconnect()
      delete globalThis.document
      delete globalThis.window
    })

    controller.connect()
    assert.equal(section.style.display, initialAge === 10 ? '' : 'none')
    for (const age of [10, 20, null]) {
      date.value = age === null ? '' : dateForAge(age)
      window.dispatchEvent(new Event('pageshow'))
      assert.equal(section.style.display, age === 10 ? '' : 'none')
      assert.equal(error.textContent, 'Invalid date')
      assert.equal(error.hidden, false)
      assert.equal(date['aria-invalid'], 'true')
    }

    date.value = dateForAge(10)
    date.dispatchEvent(new Event('change'))
    assert.equal(section.style.display, '')
    assert.equal(error.textContent, '')
    assert.equal(error.hidden, true)
    assert.equal(date['aria-invalid'], 'false')

    controller.disconnect()
    date.value = dateForAge(20)
    window.dispatchEvent(new Event('pageshow'))
    date.dispatchEvent(new Event('change'))
    assert.equal(section.style.display, '')
    controller.connect()
    assert.equal(section.style.display, 'none')
    date.value = dateForAge(10)
    window.dispatchEvent(new Event('pageshow'))
    assert.equal(section.style.display, '')
  })
}
