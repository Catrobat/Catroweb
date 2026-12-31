import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(new URL('../../assets/Api/ApiHelper.js', import.meta.url), 'utf8')
  .replace(/^import .*$/gm, '')
  .replaceAll('export class', 'class')
class AcceptLanguage {
  get() {
    return 'en'
  }
}
for (const status of [401, 404, 503]) {
  test(`an unreadable JSON error retains HTTP ${status}`, async () => {
    const Request = runInNewContext(`${source}\nApiFetch`, {
      window: { fetch: async () => new Response('not JSON', { status }) },
      AcceptLanguage,
    })
    await assert.rejects(
      new Request('/test', 'GET', undefined, 'json').run(),
      (error) => error.status === status && error.cause instanceof SyntaxError,
    )
  })
}
test('malformed successful JSON still rejects instead of becoming a successful response', async () => {
  const Request = runInNewContext(`${source}\nApiFetch`, {
    window: { fetch: async () => new Response('not JSON', { status: 200 }) },
    AcceptLanguage,
  })
  await assert.rejects(new Request('/test', 'GET', undefined, 'json').run(), SyntaxError)
})

test('a readable JSON error retains its HTTP status and body', async () => {
  const Request = runInNewContext(`${source}\nApiFetch`, {
    window: { fetch: async () => Response.json({ error: 'Unauthorized' }, { status: 401 }) },
    AcceptLanguage,
  })
  await assert.rejects(new Request('/test', 'GET', undefined, 'json').run(), (error) => {
    assert.equal(error.status, 401)
    assert.match(error.message, /Unauthorized/)
    return true
  })
})
