import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    const stubs = {
      '../../Components/AjaxController': 'export class AjaxController {}',
      '../../Components/TextField': 'export function showValidationMessage() {}',
      '../../Api/ResponseHelper': 'export const extractFieldErrors = value => value',
      '../../Security/CaptchaWidget': 'export function initCaptchaWidget() {}',
      '../../Layout/Snackbar':
        'export const SnackbarDuration = {error: 1}; export const showSnackbar = (...args) => globalThis.resetSnackbar(...args)',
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
  '../../assets/controllers/security/reset-password_controller.js'
)
hooks.deregister()

test('a failed reset request reports the network error and allows a later successful request', async (t) => {
  const messages = []
  globalThis.document = { getElementById: () => ({ value: 'user@example.org' }) }
  globalThis.window = { location: {} }
  globalThis.resetSnackbar = (...args) => messages.push(args)
  t.after(() => {
    delete globalThis.document
    delete globalThis.window
    delete globalThis.resetSnackbar
  })
  const controller = new Controller()
  controller.checkYourMailsUrlValue = '/check-email'
  controller.fetchPost = async () => {
    throw new TypeError('Failed to fetch')
  }
  await controller.requestPasswordResetEmail()
  assert.equal(messages.length, 1)
  assert.equal(messages[0][0], '#share-snackbar')
  assert.equal(window.location.href, undefined)
  controller.fetchPost = async () => new Response(null, { status: 204 })
  await controller.requestPasswordResetEmail()
  assert.equal(window.location.href, '/check-email')
})

test('a pending reset request blocks repeat submissions and releases after failure', async (t) => {
  globalThis.document = { getElementById: () => ({ value: 'user@example.org' }) }
  globalThis.resetSnackbar = () => {}
  t.after(() => {
    delete globalThis.document
    delete globalThis.resetSnackbar
  })
  const controller = new Controller()
  const pending = Promise.withResolvers()
  let calls = 0
  controller.fetchPost = () => {
    calls++
    return pending.promise
  }
  const first = controller.requestPasswordResetEmail()
  const second = controller.requestPasswordResetEmail()
  assert.equal(calls, 1)
  pending.reject(new TypeError('Offline'))
  await Promise.all([first, second])
  await controller.requestPasswordResetEmail()
  assert.equal(calls, 2)
})
