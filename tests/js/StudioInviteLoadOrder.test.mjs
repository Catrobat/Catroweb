import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(
  new URL('../../assets/Studio/StudioDetailPage.js', import.meta.url),
  'utf8',
)
const start = source.indexOf('let invitesLoadVersion')
const loadSource = source.slice(
  start < 0 ? source.indexOf('async function loadInvites()') : start,
  source.indexOf('\nasync function createInvite()'),
)

function setup(t) {
  const pending = []
  const list = { replaceChildren: t.mock.fn(), appendChild: t.mock.fn() }
  const error = t.mock.fn()
  const context = {
    fetch: () => {
      const request = Promise.withResolvers()
      pending.push(request)
      return request.promise
    },
    invitesUrl: () => '/api/studios/1/invites',
    inviteError: error,
    console: { error() {} },
    renderInvite: (invite) => invite.id,
    invitesSection: { dataset: { transNone: 'None' } },
    document: { getElementById: () => list, createElement: () => ({}) },
  }
  runInNewContext(loadSource, context)
  return { pending, list, error, load: context.loadInvites }
}

for (const outcome of ['success', 'http error', 'network error']) {
  test(`a stale invite ${outcome} cannot replace the refreshed list or show an error`, async (t) => {
    const { load, pending, list, error } = setup(t)
    const old = load()
    const fresh = load()
    pending[1].resolve({ ok: true, json: async () => ({ data: [{ id: 'new-code' }] }) })
    await fresh
    if (outcome === 'network error') pending[0].reject(new Error('offline'))
    else
      pending[0].resolve({
        ok: outcome === 'success',
        json: async () => ({ data: [{ id: 'revoked-code' }] }),
      })
    await old
    assert.equal(list.replaceChildren.mock.callCount(), 1)
    assert.equal(list.replaceChildren.mock.calls[0].arguments[0], 'new-code')
    assert.equal(error.mock.callCount(), 0)
  })
}

test('an older response body cannot overwrite a newer empty list', async (t) => {
  const { load, pending, list } = setup(t)
  const body = Promise.withResolvers()
  const old = load()
  const readBody = t.mock.fn(() => body.promise)
  pending[0].resolve({ ok: true, json: readBody })
  await new Promise(setImmediate)
  assert.equal(readBody.mock.callCount(), 1)
  const fresh = load()
  pending[1].resolve({ ok: true, json: async () => ({ data: [] }) })
  await fresh
  body.resolve({ data: [{ id: 'revoked-code' }] })
  await old
  assert.equal(list.replaceChildren.mock.callCount(), 1)
  assert.equal(list.appendChild.mock.calls[0].arguments[0].textContent, 'None')
})

test('a current failed load still shows its error', async (t) => {
  const { load, pending, error } = setup(t)
  const request = load()
  pending[0].resolve({ ok: false })
  await request
  assert.equal(error.mock.callCount(), 1)
})
