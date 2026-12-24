import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const mocks = new Map([
  [
    '../Api/ApiHelper',
    'export class ApiFetch { async run() { return { data: globalThis.notifications } } }',
  ],
  ['../Layout/BadgeCache', 'export function clearSidebarBadge() {}'],
  ['../Layout/ImageVariants', 'export function buildPictureHTML() { return "<img>" }'],
  ['../Layout/Snackbar', 'export const SnackbarDuration = {}; export function showSnackbar() {}'],
])

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (mocks.has(specifier) || specifier.startsWith('@material/') || specifier.endsWith('.css')) {
      return {
        url: `data:text/javascript,${encodeURIComponent(mocks.get(specifier) ?? '')}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    return next(specifier === '../Components/HtmlEscape' ? `${specifier}.js` : specifier, context)
  },
})

let start
let html = ''
const element = {
  dataset: { baseUrl: '', profilePath: '/app/user', unknownUser: 'Unknown user' },
  addEventListener() {},
  querySelectorAll: () => [],
  insertAdjacentHTML: (_position, content) => {
    html += content
  },
}
globalThis.document = {
  addEventListener: (_event, callback) => {
    start = callback
  },
  querySelector: () => element,
  getElementById: (id) => (id.startsWith('no-notif') ? null : element),
}
globalThis.window = { addEventListener() {} }

await import('../../assets/User/NotificationsPage.js')
hooks.deregister()

async function render(t, notification) {
  t.mock.method(globalThis, 'setTimeout', () => 0)
  html = ''
  globalThis.notifications = [{ id: '1', message: '', ...notification }]
  start()
  await new Promise(setImmediate)
  return html
}

test('a notification without a sender shows an icon and no profile link', async (t) => {
  const page = await render(t, { type: 'studio', studio: 'studio-1', message: 'Studio warning' })
  assert.match(page, /notification-broadcast-icon/)
  assert.match(page, /Studio warning/)
  assert.doesNotMatch(page, /\/app\/user/)
})

test('a sender whose account is gone is named without a link', async (t) => {
  const page = await render(t, { type: 'studio', message: '%user_link% commented in studio A.' })
  assert.match(page, />Unknown user commented in studio A\.</)
  assert.doesNotMatch(page, /\/app\/user/)
})

test('a notification with a sender links to their profile', async (t) => {
  const page = await render(t, {
    type: 'studio',
    from: 'user-1',
    from_name: 'Ada',
    message: '%user_link% commented in studio A.',
  })
  assert.match(page, /<a href="\/app\/user\/user-1">\s*<img>/)
  assert.match(page, /<a href="\/app\/user\/user-1">Ada<\/a> commented in studio A\./)
})
