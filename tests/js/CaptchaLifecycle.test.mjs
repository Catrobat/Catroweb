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
  '../../Security/LoginTokenHandler': 'export class LoginTokenHandler {}',
}

let scriptFails = false

// Stays registered: the widget script is imported while the tests run.
registerHooks({
  resolve(specifier, context, next) {
    if (scriptFails && specifier === '@cap.js/widget') {
      throw new TypeError('Failed to fetch dynamically imported module')
    }
    if (specifier in stubs) {
      return {
        url: `data:text/javascript,${encodeURIComponent(stubs[specifier])}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    if (specifier === '../../Security/CaptchaWidget') {
      return next(`${specifier}.js`, context)
    }
    return next(specifier, context)
  },
})

async function widgetScriptSettled() {
  await import('@cap.js/widget').catch(() => {})
  await new Promise((resolve) => setImmediate(resolve))
}

for (const name of ['registration', 'reset-password', 'parent-portal']) {
  const { default: Controller } = await import(
    `../../assets/controllers/security/${name}_controller.js`
  )

  function setup(t) {
    const widgets = []
    const loadError = { hidden: true }
    const reported = []
    globalThis.reportError = (error) => reported.push(error)
    const elements = {
      'captcha-container': { appendChild: (widget) => widgets.push(widget) },
      'captcha-load-error': loadError,
    }
    globalThis.document = {
      getElementById: (id) => elements[id] ?? null,
      createElement: () => ({
        setAttribute() {},
        addEventListener() {},
        remove() {
          widgets.splice(widgets.indexOf(this), 1)
        },
      }),
    }
    t.after(() => {
      scriptFails = false
      delete globalThis.document
      delete globalThis.reportError
    })
    const controller = new Controller()
    controller.captchaEndpointValue = '/captcha/'
    return { controller, widgets, loadError, reported }
  }

  test(`${name}: shows the CAPTCHA until the form disconnects`, async (t) => {
    const { controller, widgets, loadError } = setup(t)
    controller.connect()
    // A submit may fail before the widget script has loaded
    assert.equal(controller.captchaWidget.getToken(), '')
    controller.captchaWidget.reset()
    await widgetScriptSettled()
    assert.equal(widgets.length, 1)
    assert.equal(loadError.hidden, true)
    controller.disconnect()
    assert.equal(widgets.length, 0)
    assert.equal(controller.captchaWidget, null)
  })

  test(`${name}: adds no CAPTCHA when the form disconnects before it has loaded`, async (t) => {
    const { controller, widgets } = setup(t)
    controller.connect()
    controller.disconnect()
    await widgetScriptSettled()
    assert.equal(widgets.length, 0)
    assert.equal(controller.captchaWidget, null)
  })

  test(`${name}: shows one CAPTCHA after reconnecting while it loads`, async (t) => {
    const { controller, widgets } = setup(t)
    controller.connect()
    controller.disconnect()
    controller.connect()
    await widgetScriptSettled()
    assert.equal(widgets.length, 1)
    controller.disconnect()
    assert.equal(widgets.length, 0)
  })

  test(`${name}: shows an error when the CAPTCHA script fails to load`, async (t) => {
    const { controller, widgets, loadError, reported } = setup(t)
    scriptFails = true
    controller.connect()
    await widgetScriptSettled()
    assert.equal(loadError.hidden, false)
    assert.equal(reported.length, 1)
    assert.match(reported[0].message, /Failed to fetch/)
    assert.equal(widgets.length, 0)
    // The form stays usable: a submit without a token is refused by the server
    assert.equal(controller.captchaWidget.getToken(), '')
    controller.captchaWidget.reset()
  })

  test(`${name}: shows no error when the form disconnects before the script fails`, async (t) => {
    const { controller, loadError, reported } = setup(t)
    scriptFails = true
    controller.connect()
    controller.disconnect()
    await widgetScriptSettled()
    assert.equal(loadError.hidden, true)
    assert.equal(reported.length, 0)
  })
}
