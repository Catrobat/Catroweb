import assert from 'node:assert/strict'
import test from 'node:test'

import { usernameToSave } from '../../assets/User/ProfileUsername.js'

test('an unchanged username is not sent', () => {
  assert.equal(usernameToSave(' Catrobat', ' Catrobat'), undefined)
})

test('an untouched username with a line break is not sent', () => {
  // The text field's form value has the line break removed.
  assert.equal(usernameToSave('Catrobat', 'Catro\nbat'), undefined)
  assert.equal(usernameToSave('Catrobat', 'Catro\r\nbat'), undefined)
})

test('a changed username is sent trimmed', () => {
  assert.equal(usernameToSave('New Name ', 'Catrobat'), 'New Name')
  assert.equal(usernameToSave(' Catrobat Fan', ' Catrobat'), 'Catrobat Fan')
})

test('no username in the form sends none', () => {
  assert.equal(usernameToSave(undefined, 'Catrobat'), undefined)
})
