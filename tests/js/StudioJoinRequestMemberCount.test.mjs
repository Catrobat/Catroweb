import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

// Resolve extensionless imports as Vite does, without styles.
registerHooks({
  resolve(specifier, context, next) {
    if (specifier.endsWith('.css')) {
      return { url: 'data:text/javascript,', format: 'module', shortCircuit: true }
    }
    const path = /^\.\.?\//.test(specifier) && !/\.m?js$/.test(specifier) ? '.js' : ''
    const resolved = next(specifier + path, context)
    return resolved.url.includes('/assets/') ? { ...resolved, format: 'module' } : resolved
  },
})

async function resolveRequest(action) {
  const memberCount = { textContent: '1' }
  globalThis.document = {
    addEventListener() {},
    getElementById: () => null,
    querySelector: () => null,
    querySelectorAll: (selector) => (selector === '.member_count' ? [memberCount] : []),
  }
  globalThis.fetch = async () => new Response(null, { status: 200 })

  const { default: JoinRequests } = await import(
    '../../assets/controllers/studio/join-requests_controller.js'
  )
  await JoinRequests.prototype._handleAction.call(
    {
      pendingActions: new Set(),
      joinRequestsUrlValue: '/join-requests',
      element: { dataset: {} },
      _setActionButtonsDisabled() {},
    },
    'request-1',
    action,
  )

  return memberCount.textContent
}

test('accepting a join request increases the member count', async () => {
  assert.equal(await resolveRequest('accept'), '2')
})

test('declining a join request keeps the member count', async () => {
  assert.equal(await resolveRequest('decline'), '1')
})
