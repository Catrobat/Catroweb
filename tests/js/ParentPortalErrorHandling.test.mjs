import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const snackbars = []
const validationMessages = []

const modules = new Map([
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

const { default: ParentPortalController } = await import(
  '../../assets/controllers/security/parent-portal_controller.js'
)

test('requestManagementLink resets button and shows snackbar when 422 body is invalid JSON', async () => {
  snackbars.length = 0
  validationMessages.length = 0

  const submitBtn = { disabled: false, textContent: 'Send link' }
  globalThis.document = {
    getElementById(id) {
      if (id === 'parent-email') return { value: 'parent@example.org' }
      if (id === 'parent-portal-submit') return submitBtn
      return null
    },
  }

  const controller = new ParentPortalController()
  controller.sendLinkPathValue = '/api/parent/link'
  controller.sendingMessageValue = 'Sending...'
  controller.errorMessageValue = 'Something went wrong'
  controller.fetchPost = async () => ({
    status: 422,
    json: async () => {
      throw new SyntaxError('Unexpected token')
    },
  })

  await controller.requestManagementLink()

  assert.equal(submitBtn.disabled, false)
  assert.equal(submitBtn.textContent, 'Send link')
  assert.deepEqual(validationMessages, [['', 'parent-email']])
  assert.deepEqual(snackbars, [['#share-snackbar', 'Something went wrong', 5000]])
})

for (const status of [429, 403, 500]) {
  test(`correcting an invalid email clears its field error before a ${status} response`, async () => {
    snackbars.length = 0
    validationMessages.length = 0
    const email = { value: 'invalid' }
    const submit = { disabled: false, textContent: 'Send link' }
    globalThis.document = {
      getElementById: (id) =>
        id === 'parent-email' ? email : id === 'parent-portal-submit' ? submit : null,
    }
    const controller = new ParentPortalController()
    controller.fetchPost = async () => ({
      status: 422,
      json: async () => ({ email: 'Invalid email' }),
    })
    await controller.requestManagementLink()
    assert.deepEqual(validationMessages.at(-1), ['Invalid email', 'parent-email'])
    email.value = 'parent@example.org'
    controller.fetchPost = async () => {
      assert.deepEqual(validationMessages.at(-1), ['', 'parent-email'])
      return { status }
    }
    await controller.requestManagementLink()
    assert.deepEqual(validationMessages.at(-1), ['', 'parent-email'])
    assert.equal(submit.disabled, false)
  })
}
