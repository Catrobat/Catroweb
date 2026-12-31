import assert from 'node:assert/strict'
import test from 'node:test'
import { LoginTokenHandler } from '../../assets/Security/LoginTokenHandler.js'

test('login ignores repeated submission while pending and permits retry after failure', async (t) => {
  globalThis.document = { getElementById: () => ({ dataset: {} }) }
  t.after(() => {
    delete globalThis.document
  })
  const handler = new LoginTokenHandler()
  handler.showLoginError = () => {}
  let calls = 0
  const pending = Promise.withResolvers()
  t.mock.method(globalThis, 'fetch', () => {
    calls++
    return pending.promise
  })
  const first = handler.login({ username: 'user', password: 'password' })
  handler.login({ username: 'user', password: 'password' })
  assert.equal(calls, 1)
  pending.resolve({ ok: false, status: 401, json: async () => ({}) })
  await first
  await handler.login({ username: 'user', password: 'password' })
  assert.equal(calls, 2)
})
