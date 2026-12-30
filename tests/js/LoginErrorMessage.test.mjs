import assert from 'node:assert/strict'
import test from 'node:test'

import { LoginTokenHandler } from '../../assets/Security/LoginTokenHandler.js'

const ALERTS = [
  'login-alert',
  'login-alert-suspended',
  'login-alert-throttled',
  'login-alert-error',
]

/** Signs in against a stubbed API and returns the ids of the alerts the page then shows. */
async function shownAlerts(t, fetchStub) {
  const alerts = Object.fromEntries(ALERTS.map((id) => [id, { style: { display: 'none' } }]))
  const elements = { 'js-api-routing': { dataset: {} }, ...alerts }
  globalThis.document = { getElementById: (id) => elements[id] ?? null }
  t.after(() => delete globalThis.document)
  t.mock.method(globalThis, 'fetch', fetchStub)

  new LoginTokenHandler().login({ username: 'user', password: 'secret' })
  await new Promise(setImmediate)

  return ALERTS.filter((id) => alerts[id].style.display === 'block')
}

const answer = (status, body) => async () => ({ ok: false, status, json: async () => body })

test('wrong credentials are reported as wrong credentials', async (t) => {
  assert.deepEqual(await shownAlerts(t, answer(401, { code: 401 })), ['login-alert'])
})

test('a suspended account is reported as suspended', async (t) => {
  const stub = answer(401, { error_code: 'account_suspended' })
  assert.deepEqual(await shownAlerts(t, stub), ['login-alert-suspended'])
})

test('a throttled login does not blame the password', async (t) => {
  const stub = answer(401, { error_code: 'too_many_login_attempts' })
  assert.deepEqual(await shownAlerts(t, stub), ['login-alert-throttled'])
})

test('a server error does not blame the password', async (t) => {
  const stub = async () => ({
    ok: false,
    status: 500,
    json: async () => {
      throw new SyntaxError('Unexpected token <')
    },
  })
  assert.deepEqual(await shownAlerts(t, stub), ['login-alert-error'])
})

test('a network error does not blame the password', async (t) => {
  const stub = async () => {
    throw new TypeError('Failed to fetch')
  }
  assert.deepEqual(await shownAlerts(t, stub), ['login-alert-error'])
})
