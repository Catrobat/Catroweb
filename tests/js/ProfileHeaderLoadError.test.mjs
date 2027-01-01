import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'
import { runInNewContext } from 'node:vm'

const source = readFileSync(new URL('../../assets/User/ProfilePage.js', import.meta.url), 'utf8')
const initProfileHeader = source.match(/^function initProfileHeader\(.*?^\}/ms)[0]

test('a failed profile request shows an error message', async () => {
  const snackbars = []
  const header = { dataset: { baseUrl: '', userId: '1' } }
  const follower = { dataset: { somethingWentWrongError: 'Something went wrong' } }

  runInNewContext(`${initProfileHeader}\ninitProfileHeader()`, {
    document: {
      querySelector: (selector) => (selector === '.js-profile' ? header : follower),
      querySelectorAll: () => [],
    },
    fetch: () => Promise.resolve({ ok: false, status: 500 }),
    console: { error() {} },
    showSnackbar: (_target, message) => snackbars.push(message),
    SnackbarDuration: {},
  })
  await setImmediate()

  assert.deepEqual(snackbars, ['Something went wrong'])
})
