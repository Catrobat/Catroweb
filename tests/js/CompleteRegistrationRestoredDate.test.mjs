import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'
import { ageFromDateOfBirth } from '../../assets/Security/Age.js'

const source = readFileSync(
  new URL('../../assets/Security/CompleteRegistrationPage.js', import.meta.url),
  'utf8',
).replace(/^import .*$/gm, '')
const year = new Date().getUTCFullYear()
const childDate = `${year - 10}-01-01`
const adultDate = `${year - 20}-01-01`

for (const initial of ['', childDate, adultDate]) {
  test(`parent field matches an initial date of ${initial || 'empty'}`, () => {
    const handlers = {}
    const date = {
      value: initial,
      addEventListener: (name, fn) => {
        handlers[name] = fn
      },
    }
    const section = { style: { display: 'none' } }
    runInNewContext(source, {
      document: { getElementById: (id) => (id === 'date-of-birth' ? date : section) },
      window: {
        addEventListener: (name, fn) => {
          handlers[name] = fn
        },
      },
      ageFromDateOfBirth,
    })
    assert.equal(section.style.display, initial === childDate ? '' : 'none')
    date.value = childDate
    handlers.pageshow?.()
    assert.equal(section.style.display, '')
    date.value = adultDate
    handlers.change()
    assert.equal(section.style.display, 'none')
  })
}
