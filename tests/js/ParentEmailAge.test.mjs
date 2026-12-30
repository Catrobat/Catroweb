import assert from 'node:assert/strict'
import test from 'node:test'

import { ageFromDateOfBirth } from '../../assets/Security/Age.js'

const ageAt = (dateOfBirth, now) => ageFromDateOfBirth(dateOfBirth, new Date(now))

test('a child is still 13 on the afternoon before the 14th birthday', () => {
  // Four leap days in between: an average year would already count 14.
  assert.equal(ageAt('2012-01-15', '2026-01-14T13:00:00Z'), 13)
})

test('a child is 14 from the start of the 14th birthday', () => {
  // Three leap days in between: an average year would still count 13.
  assert.equal(ageAt('2012-12-31', '2026-12-31T00:00:00Z'), 14)
})

test('a birthday on 29 February counts from 1 March in other years', () => {
  assert.equal(ageAt('2012-02-29', '2026-02-28T23:59:00Z'), 13)
  assert.equal(ageAt('2012-02-29', '2026-03-01T00:00:00Z'), 14)
})

test('the birthday starts with the UTC date, as on the server', () => {
  assert.equal(ageAt('2012-06-15', '2026-06-14T23:59:00Z'), 13)
  assert.equal(ageAt('2012-06-15', '2026-06-15T00:00:00Z'), 14)
})
