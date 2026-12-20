import assert from 'node:assert/strict'
import test from 'node:test'

import {
  LoginTokenHandler,
  readHandoffChallenge,
  withHandoffCode,
} from '../../assets/Security/LoginTokenHandler.js'

const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM'

test('reads the app handoff challenge', () => {
  assert.equal(readHandoffChallenge(`?app_handoff_challenge=${CHALLENGE}&x=1`), CHALLENGE)
})

test('ignores a missing or malformed challenge', () => {
  for (const search of [
    '',
    '?app_handoff_challenge=',
    '?app_handoff_challenge=short',
    `?app_handoff_challenge=${CHALLENGE}=`,
  ]) {
    assert.equal(readHandoffChallenge(search), null)
  }
})

test('puts the code into the fragment, replacing one the target had', () => {
  assert.equal(withHandoffCode('/app/?a=1#top', 'a b'), '/app/?a=1#app_handoff_code=a%20b')
})

test('a target whose path starts with // stays on this site', () => {
  const elements = {
    'js-api-routing': { dataset: { index: '/app/' } },
    'target-path': { value: 'https://share.catrobat.org//evil.example/x' },
  }
  globalThis.document = { getElementById: (id) => elements[id] ?? null }
  globalThis.window = { location: { origin: 'https://share.catrobat.org' } }
  try {
    const target = new LoginTokenHandler().getRedirectUri()
    assert.equal(new URL(target, 'https://other.invalid').origin, 'https://share.catrobat.org')
  } finally {
    delete globalThis.document
    delete globalThis.window
  }
})
