import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

for (const name of ['registration', 'reset-password', 'parent-portal']) {
  const source = readFileSync(
    new URL(`../../assets/controllers/security/${name}_controller.js`, import.meta.url),
    'utf8',
  )
    .replace(/^import .*$/gm, '')
    .replace('export default class', 'class RegistrationController')

  function setup() {
    const pending = []
    const Controller = runInNewContext(`${source}\nRegistrationController`, {
      AjaxController: class {},
      document: { getElementById: () => null },
      initCaptchaWidget() {
        const request = Promise.withResolvers()
        pending.push(request)
        return request.promise
      },
    })
    const controller = new Controller()
    controller.captchaEndpointValue = '/captcha/'
    return { controller, pending }
  }

  test(`${name}: destroys a widget initialized after disconnect`, async (t) => {
    const { controller, pending } = setup()
    const widget = { destroy: t.mock.fn() }
    controller.connect()
    controller.disconnect()
    pending[0].resolve(widget)
    await pending[0].promise
    assert.equal(controller.captchaWidget, null)
    assert.equal(widget.destroy.mock.callCount(), 1)
  })

  test(`${name}: an older initialization cannot replace the reconnected widget`, async (t) => {
    const { controller, pending } = setup()
    const oldWidget = { destroy: t.mock.fn() }
    const newWidget = { destroy: t.mock.fn() }
    controller.connect()
    controller.disconnect()
    controller.connect()
    pending[1].resolve(newWidget)
    await pending[1].promise
    pending[0].resolve(oldWidget)
    await pending[0].promise
    assert.equal(controller.captchaWidget, newWidget)
    assert.equal(oldWidget.destroy.mock.callCount(), 1)
    assert.equal(newWidget.destroy.mock.callCount(), 0)
    controller.disconnect()
    assert.equal(newWidget.destroy.mock.callCount(), 1)
    assert.equal(controller.captchaWidget, null)
  })
}
