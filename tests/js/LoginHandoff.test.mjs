import assert from 'node:assert/strict'
import test from 'node:test'

import { readHandoffChallenge, withHandoffCode } from '../../assets/Security/LoginTokenHandler.js'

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
