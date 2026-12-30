import assert from 'node:assert/strict'
import test from 'node:test'
import { OAuthHandler } from '../../assets/Security/OAuthHandler.js'

test('OAuthHandler handles missing .js-oauth-greeting element without throwing', async (t) => {
  const prevDocument = globalThis.document
  globalThis.document = { querySelector: () => null }
  t.after(() => {
    globalThis.document = prevDocument
  })

  const handler = new OAuthHandler()
  assert.equal(handler.show, undefined)
  await assert.doesNotReject(() => handler.showOAuthFirstLoginInformationIfNecessary())
})

test('OAuthHandler tolerates localStorage errors when checking oauthSignIn', async (t) => {
  const prevDocument = globalThis.document
  const prevLocalStorage = globalThis.localStorage
  globalThis.document = {
    querySelector: () => ({
      dataset: {
        isFirstOauthLogin: '0',
        transInfo: 'Info',
        transTitle: 'Title',
        transOk: 'OK',
      },
    }),
  }
  globalThis.localStorage = {
    getItem() {
      throw new Error('SecurityError')
    },
  }
  t.after(() => {
    globalThis.document = prevDocument
    globalThis.localStorage = prevLocalStorage
  })

  const handler = new OAuthHandler()
  await assert.doesNotReject(() => handler.showOAuthFirstLoginInformationIfNecessary())
})
