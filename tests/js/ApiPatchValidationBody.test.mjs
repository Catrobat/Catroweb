import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

for (const invalid of [false, true]) {
  test(`PATCH waits for ${invalid ? 'failed' : 'valid'} validation body before finishing`, async () => {
    const body = Promise.withResolvers()
    const calls = []
    const source = readFileSync(new URL('../../assets/Api/ApiHelper.js', import.meta.url), 'utf8')
      .replace(/^import .*$/gm, '')
      .replaceAll('export class', 'class')
    const Request = runInNewContext(`${source}\nApiPatchFetch`, {
      window: { fetch: async () => ({ status: 422, json: () => body.promise }) },
      MessageDialogs: {
        showErrorMessage: (message) => calls.push(message),
        showErrorList: () => calls.push('validation'),
      },
      console: { error() {} },
      AcceptLanguage: class {
        get() {
          return 'en'
        }
      },
    })
    new Request(
      '/profile',
      {},
      'Profile',
      'Failed',
      () => {},
      {},
      () => calls.push('final'),
    ).run()
    await new Promise(setImmediate)
    assert.deepEqual(calls, [])
    if (invalid) body.reject(new Error('Connection lost'))
    else body.resolve({ error: { details: [{ message: 'Invalid name' }] } })
    await new Promise(setImmediate)
    assert.deepEqual(calls, [invalid ? 'Failed' : 'validation', 'final'])
  })
}
