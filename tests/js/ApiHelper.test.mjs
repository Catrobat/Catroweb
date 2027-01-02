import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'

const dialogsUrl = 'data:text/javascript,export default { showErrorMessage() {} }'
const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../Components/MessageDialogs') {
      return { url: dialogsUrl, shortCircuit: true }
    }
    return { ...next(specifier, context), format: 'module' }
  },
})
const { ApiDeleteFetch, ApiPatchFetch } = await import('../../assets/Api/ApiHelper.js')
hooks.deregister()
const { default: MessageDialogs } = await import(dialogsUrl)

test('PATCH asks for errors in the site language', async (t) => {
  let headers
  globalThis.document = { getElementById: () => ({ dataset: { appLanguage: 'de_DE' } }) }
  globalThis.window = {
    fetch: async (_url, options) => {
      headers = options.headers
      return new Response(null, { status: 204 })
    },
  }
  t.after(() => {
    delete globalThis.document
    delete globalThis.window
  })

  new ApiPatchFetch('/test', {}, 'Test request', 'Fallback error', () => {}).run()
  await setImmediate()

  assert.equal(headers['Accept-Language'], 'de_DE')
})

for (const [method, createRequest] of [
  ['PATCH', (...args) => new ApiPatchFetch('/test', {}, 'Test request', ...args)],
  ['DELETE', (...args) => new ApiDeleteFetch('/test', 'Test request', ...args)],
]) {
  for (const { name, mapping, status = 404, message, callbacks } of [
    { name: 'omitted mapping', mapping: [], message: 'Fallback error', callbacks: [] },
    { name: 'undefined mapping', mapping: [undefined], message: 'Fallback error' },
    { name: 'null mapping', mapping: [null], message: 'Fallback error' },
    { name: 'custom message', mapping: [{ 404: 'Custom error' }], message: 'Custom error' },
    {
      name: 'custom handler',
      mapping: [{ 404: (response) => MessageDialogs.showErrorMessage(response.statusText) }],
      message: 'Not Found',
    },
    { name: 'non-matching status', mapping: [{ 403: 'Forbidden' }], message: 'Fallback error' },
    { name: 'unsupported mapping entry', mapping: [{ 404: null }], message: 'Fallback error' },
    { name: '204 response', mapping: [null], status: 204, callbacks: ['success', 'final'] },
  ]) {
    test(`${method} handles ${name}`, async (t) => {
      const response = new Response(null, { status, statusText: status === 404 ? 'Not Found' : '' })
      globalThis.window = { fetch: async () => response }
      t.after(() => {
        delete globalThis.window
      })

      const log = t.mock.method(console, 'error', () => {})
      const showError = t.mock.method(MessageDialogs, 'showErrorMessage', () => {})
      const calls = []
      const success = () => calls.push('success')
      const optionalArgs = mapping.length ? [...mapping, () => calls.push('final')] : []

      createRequest('Fallback error', success, ...optionalArgs).run()
      await setImmediate()

      assert.deepEqual(calls, callbacks ?? ['final'])
      assert.deepEqual(
        showError.mock.calls.map(({ arguments: args }) => args),
        message ? [[message]] : [],
      )
      assert.deepEqual(
        log.mock.calls.map(({ arguments: args }) => args),
        status === 204 ? [] : [[`Test request ERROR ${status}`, response]],
      )
    })
  }
}

for (const [method, createRequest] of [
  ['PATCH', (...args) => new ApiPatchFetch('/test', {}, 'Test request', ...args)],
  ['DELETE', (...args) => new ApiDeleteFetch('/test', 'Test request', ...args)],
]) {
  for (const reject of [false, true]) {
    test(`${method} waits for an asynchronous error handler and catches rejection (${reject})`, async (t) => {
      const oldWindow = globalThis.window
      globalThis.window = { fetch: async () => new Response(null, { status: 403 }) }
      t.after(() => {
        globalThis.window = oldWindow
      })
      t.mock.method(console, 'error', () => {})
      const showError = t.mock.method(MessageDialogs, 'showErrorMessage', () => {})
      const pending = Promise.withResolvers()
      // Attach a rejection observer so a broken implementation cannot leak rejection into other tests.
      pending.promise.catch(() => {})
      const events = []
      createRequest(
        'Fallback error',
        () => events.push('success'),
        {
          403: () => {
            events.push('handler')
            return pending.promise
          },
        },
        () => events.push('final'),
      ).run()
      await setImmediate()
      assert.deepEqual(events, ['handler'])
      if (reject) pending.reject(new Error('Handler failed'))
      else pending.resolve()
      await setImmediate()
      assert.deepEqual(events, ['handler', 'final'])
      assert.deepEqual(
        showError.mock.calls.map((call) => call.arguments),
        reject ? [['Fallback error']] : [],
      )
    })
  }
}
