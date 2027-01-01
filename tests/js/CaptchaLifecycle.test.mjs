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

// Stays registered: the widget script is imported while the tests run.
registerHooks({
  resolve(specifier, context, next) {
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

async function widgetScriptLoaded() {
  await import('@cap.js/widget')
  await new Promise((resolve) => setImmediate(resolve))
}

for (const name of ['registration', 'reset-password', 'parent-portal']) {
  const { default: Controller } = await import(
    `../../assets/controllers/security/${name}_controller.js`
  )

  function setup(t) {
    const widgets = []
    const container = { appendChild: (widget) => widgets.push(widget) }
    globalThis.document = {
      getElementById: (id) => (id === 'captcha-container' ? container : null),
      createElement: () => ({
        setAttribute() {},
        addEventListener() {},
        remove() {
          widgets.splice(widgets.indexOf(this), 1)
        },
      }),
    }
    t.after(() => {
      delete globalThis.document
    })
    const controller = new Controller()
    controller.captchaEndpointValue = '/captcha/'
    return { controller, widgets }
  }

  test(`${name}: shows the CAPTCHA until the form disconnects`, async (t) => {
    const { controller, widgets } = setup(t)
    controller.connect()
    // A submit may fail before the widget script has loaded
    assert.equal(controller.captchaWidget.getToken(), '')
    controller.captchaWidget.reset()
    await widgetScriptLoaded()
    assert.equal(widgets.length, 1)
    controller.disconnect()
    assert.equal(widgets.length, 0)
    assert.equal(controller.captchaWidget, null)
  })

  test(`${name}: adds no CAPTCHA when the form disconnects before it has loaded`, async (t) => {
    const { controller, widgets } = setup(t)
    controller.connect()
    controller.disconnect()
    await widgetScriptLoaded()
    assert.equal(widgets.length, 0)
    assert.equal(controller.captchaWidget, null)
  })

  test(`${name}: shows one CAPTCHA after reconnecting while it loads`, async (t) => {
    const { controller, widgets } = setup(t)
    controller.connect()
    controller.disconnect()
    controller.connect()
    await widgetScriptLoaded()
    assert.equal(widgets.length, 1)
    controller.disconnect()
    assert.equal(widgets.length, 0)
  })
}
