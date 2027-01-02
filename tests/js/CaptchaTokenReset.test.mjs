import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const stubs = {
  '@cap.js/widget': '',
  '../../Api/ResponseHelper': 'export function extractFieldErrors() { return {} }',
  '../../Components/AjaxController': 'export class AjaxController {}',
  '../../Components/TextField': 'export function showValidationMessage() {}',
  '../../Layout/Snackbar':
    'export const SnackbarDuration = {error: 1}; export function showSnackbar() {}',
  '../../Security/CaptchaWidget': 'export function initCaptchaWidget() {}',
  '../../Security/LoginTokenHandler': 'export class LoginTokenHandler { login() {} }',
}

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier in stubs) {
      return {
        url: `data:text/javascript,${encodeURIComponent(stubs[specifier])}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    return next(specifier, context)
  },
})

const { initCaptchaWidget } = await import('../../assets/Security/CaptchaWidget.js')
const { default: Registration } = await import(
  '../../assets/controllers/security/registration_controller.js'
)
const { default: PasswordReset } = await import(
  '../../assets/controllers/security/reset-password_controller.js'
)
const { default: ParentPortal } = await import(
  '../../assets/controllers/security/parent-portal_controller.js'
)

const forms = {
  registration: {
    Controller: Registration,
    submit: (controller) => controller.register(),
    keepsToken: [201, 422],
  },
  'password reset': {
    Controller: PasswordReset,
    submit: (controller) => controller.requestPasswordResetEmail(),
    keepsToken: [204, 422],
  },
  'parent portal': {
    Controller: ParentPortal,
    submit: (controller) => controller.requestManagementLink(),
    keepsToken: [204, 422],
  },
}

test('the widget forgets its token once it is reset or expires', async (t) => {
  t.after(() => {
    delete globalThis.document
  })
  const added = Promise.withResolvers()
  const widget = Object.assign(new EventTarget(), {
    setAttribute() {},
    reset() {
      this.dispatchEvent(new Event('reset'))
    },
  })
  globalThis.document = {
    getElementById: () => ({ appendChild: added.resolve }),
    createElement: () => widget,
  }
  const captcha = initCaptchaWidget('https://cap.example.org/key/')
  await added.promise
  const solve = (token) =>
    widget.dispatchEvent(Object.assign(new Event('solve'), { detail: { token } }))

  solve('first')
  assert.equal(captcha.getToken(), 'first')
  captcha.reset()
  assert.equal(captcha.getToken(), '')

  solve('second')
  assert.equal(captcha.getToken(), 'second')
  // The widget fires the same event when a token expires
  widget.dispatchEvent(new Event('reset'))
  assert.equal(captcha.getToken(), '')
})

for (const [name, { Controller, submit, keepsToken }] of Object.entries(forms)) {
  test(`the ${name} form asks for a new CAPTCHA once the token may be used up`, async (t) => {
    t.mock.method(console, 'error', () => {})
    t.after(() => {
      delete globalThis.document
      delete globalThis.window
    })
    const element = {
      value: 'parent@example.org',
      classList: { add() {}, remove() {} },
      style: {},
    }
    globalThis.document = { getElementById: () => element }
    globalThis.window = { location: {} }

    const resetsAfter = async (respond) => {
      let resets = 0
      const controller = new Controller()
      controller.captchaWidget = { getToken: () => 'token', reset: () => resets++ }
      controller.fetchPost = respond
      await submit(controller)
      return resets
    }
    const answer = (status) => async () => ({
      status,
      text: async () => '{}',
      json: async () => ({}),
    })

    for (const status of [403, 429, 500]) {
      assert.equal(await resetsAfter(answer(status)), 1, `status ${status}`)
    }
    for (const status of keepsToken) {
      assert.equal(await resetsAfter(answer(status)), 0, `status ${status}`)
    }
    const dropped = async () => {
      throw new TypeError('Failed to fetch')
    }
    assert.equal(await resetsAfter(dropped), 1, 'network error')
  })
}

hooks.deregister()
