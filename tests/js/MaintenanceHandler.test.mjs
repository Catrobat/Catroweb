import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { test } from 'node:test'

const source = await readFile(
  new URL('../../assets/Index/MaintenanceHandler.js', import.meta.url),
  'utf8',
)
// The handler's only import is not needed to close a banner.
const code = source.replace(/^import .*$/m, '')
const { MaintenanceHandler } = await import(`data:text/javascript,${encodeURIComponent(code)}`)

async function closeBanner(fakeFetch) {
  globalThis.fetch = fakeFetch
  const el = { style: { display: 'none' } }
  // No #maintenance-container, so the constructor does nothing.
  globalThis.document = { getElementById: () => null }
  new MaintenanceHandler().sendCloseEvent(1, '/close/1', el)
  await new Promise((resolve) => setImmediate(resolve))
  return el.style.display
}

test('the banner stays hidden only when closing succeeds', async (t) => {
  t.mock.method(console, 'error', () => {})

  assert.equal(await closeBanner(async () => ({ ok: true })), 'none')
  assert.equal(await closeBanner(async () => ({ ok: false, status: 500 })), '')
  assert.equal(await closeBanner(() => Promise.reject(new Error('offline'))), '')
})
