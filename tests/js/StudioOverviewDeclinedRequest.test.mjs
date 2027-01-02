import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const escapeStubs =
  'export const escapeHtml = (s) => String(s); export const escapeAttr = (s) => String(s);'
const modules = new Map([
  ['@hotwired/stimulus', 'export class Controller {}'],
  ['../../Components/ClipboardHelper', 'export function shareOrCopy() {}'],
  ['../../Components/HtmlEscape', escapeStubs],
  ['../../Layout/ImageVariants', 'export function buildPictureHTML() { return "" }'],
  [
    '../../Layout/Snackbar',
    'export const SnackbarDuration = {}; export function showSnackbar() {} export function replaceSnackbar() {}',
  ],
  ['../../Security/AccountStateErrorHandler', 'export async function handleAccountState403() {}'],
  ['../../Api/AcceptLanguage', 'export default class { get() { return "en" } }'],
])

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../../Components/PendingButton') {
      return next(`${specifier}.js`, context)
    }
    if (modules.has(specifier)) {
      return {
        url: `data:text/javascript,${encodeURIComponent(modules.get(specifier))}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    return next(specifier, context)
  },
})
const { default: OverviewController } = await import(
  '../../assets/controllers/studio/overview_controller.js'
)
hooks.deregister()

// The card of a studio in Explore, as a logged-in non-member sees it
function exploreCard(studio) {
  const controller = new OverviewController()
  controller.element = { dataset: { transDeclined: 'Declined', transJoin: 'Join' } }
  controller.isLoggedInValue = true
  controller.studioDetailsPathValue = '/app/studio/__ID__'
  controller._readTranslations()

  return controller._buildStudioCard({ id: '1', name: 'Studio', ...studio }, false)
}

test('a declined request shows as declined instead of offering Join again', () => {
  const card = exploreCard({ is_public: false, join_request_status: 'declined' })

  assert.doesNotMatch(card, /data-action="join"/)
  assert.match(card, /studios-list-item--pill-declined">Declined</)
})

test('a leftover declined request does not block a public studio', () => {
  const card = exploreCard({ is_public: true, join_request_status: 'declined' })

  assert.match(card, /data-action="join"/)
  assert.doesNotMatch(card, /pill-declined/)
})

test('a leftover approved request still allows asking again', () => {
  const card = exploreCard({ is_public: false, join_request_status: 'approved' })

  assert.match(card, /data-action="join"/)
})

test('a 409 from joining refreshes both My Studios and Explore', async () => {
  const controller = new OverviewController()
  controller.isLoggedInValue = true
  controller.apiBaseUrlValue = '/api'
  controller.element = { dataset: {}, querySelectorAll: () => [] }
  controller._readTranslations()

  const refreshed = []
  controller._fetchMyStudios = async (options) => {
    refreshed.push(['my', options])
  }
  controller._resetAndRefetchExplore = async () => {
    refreshed.push(['explore'])
  }

  const originalFetch = globalThis.fetch
  const originalCSS = globalThis.CSS
  globalThis.fetch = async () => ({ ok: false, status: 409 })
  globalThis.CSS = { escape: String }
  try {
    await controller._joinStudio('1')
  } finally {
    globalThis.fetch = originalFetch
    globalThis.CSS = originalCSS
  }

  assert.deepEqual(refreshed, [['my', { reset: true }], ['explore']])
})
