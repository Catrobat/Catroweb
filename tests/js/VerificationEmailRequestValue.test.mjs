import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

test('editing the address during a request does not mark the unsent address as saved', async () => {
  const pending = Promise.withResolvers()
  const requests = []
  const source = readFileSync(
    new URL('../../assets/controllers/security/verify-pending_controller.js', import.meta.url),
    'utf8',
  )
    .replace(/^import .*$/gm, '')
    .replace('export default class', 'class VerificationController')
  const controller = runInNewContext(`${source}\nnew VerificationController()`, {
    Controller: class {},
    AcceptLanguage: class {
      get() {
        return 'en'
      }
    },
    fetch: (_url, options) => {
      requests.push(JSON.parse(options.body))
      return pending.promise
    },
  })
  controller.emailTarget = { value: 'old@example.org', focus() {} }
  controller.formTarget = { reportValidity: () => true }
  controller.submitTarget = { disabled: false }
  controller.feedbackTarget = {}
  controller.connect()
  controller.emailTarget.value = 'sent@example.org'
  const request = controller.change({ preventDefault() {} })
  controller.emailTarget.value = 'unsent@example.org'
  pending.resolve({ status: 204 })
  await request
  assert.equal(controller.currentEmail, 'sent@example.org')
  await controller.change({ preventDefault() {} })
  assert.equal(requests.length, 2)
  assert.equal(requests[1].email, 'unsent@example.org')
})
