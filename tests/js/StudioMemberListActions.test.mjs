import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const snackbars = []
const swalResult = { isConfirmed: true }

const modules = new Map([
  ['@hotwired/stimulus', 'export class Controller {}'],
  ['@material/web/iconbutton/icon-button.js', ''],
  ['@material/web/menu/menu-item.js', ''],
  ['@material/web/menu/menu.js', ''],
  [
    '../../Components/HtmlEscape',
    'export const escapeHtml = (s) => String(s); export const escapeAttr = (s) => String(s);',
  ],
  ['../../Layout/ImageVariants', 'export function buildPictureHTML() { return "" }'],
  [
    '../../Layout/Snackbar',
    'export const SnackbarDuration = { error: 5000 }; export function showSnackbar(...args) { globalThis.__snackbars.push(args); }',
  ],
  [
    'sweetalert2',
    'export default { fire: async (options) => { globalThis.__swalOptions = options; return globalThis.__swalResult } };',
  ],
])

globalThis.__snackbars = snackbars
globalThis.__swalResult = swalResult

registerHooks({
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

const { default: MemberListController } = await import(
  '../../assets/controllers/studio/member-list_controller.js'
)

test('promoteMemberToAdmin shows error snackbar and re-enables button on network error', async () => {
  snackbars.length = 0
  globalThis.__swalResult = { isConfirmed: true }
  let reloaded = false
  globalThis.window = {
    location: {
      reload: () => {
        reloaded = true
      },
    },
  }
  globalThis.fetch = async () => {
    throw new Error('Network down')
  }

  const button = {
    disabled: false,
    dataset: {
      url: '/api/studios/1/members/2/promote',
      errorMessage: 'Action failed',
    },
  }

  const controller = new MemberListController()
  controller.element = { dataset: {} }
  await controller.promoteMemberToAdmin({ currentTarget: button })

  assert.equal(reloaded, false)
  assert.equal(button.disabled, false)
  assert.deepEqual(snackbars, [['#share-snackbar', 'Action failed', 5000]])
})

test('banUserFromStudio reloads on 204 and skips fetch when cancelled', async () => {
  snackbars.length = 0
  let fetchCalled = false
  let reloaded = false
  globalThis.window = {
    location: {
      reload: () => {
        reloaded = true
      },
    },
  }
  globalThis.fetch = async () => {
    fetchCalled = true
    return { status: 204 }
  }

  const button = {
    disabled: false,
    dataset: {
      url: '/api/studios/1/members/2/ban',
      errorMessage: 'Ban failed',
    },
  }

  const controller = new MemberListController()
  controller.element = { dataset: {} }
  globalThis.__swalResult = { isConfirmed: false }
  await controller.banUserFromStudio({ currentTarget: button })
  assert.equal(fetchCalled, false)

  globalThis.__swalResult = { isConfirmed: true }
  await controller.banUserFromStudio({ currentTarget: button })
  assert.equal(fetchCalled, true)
  assert.equal(reloaded, true)
  assert.equal(button.disabled, false)
})

test('loadMoreMembers shows error snackbar on non-ok response and network error', async () => {
  snackbars.length = 0
  globalThis.window = { location: { origin: 'https://share.catrobat.org' } }
  const loadMoreTarget = { disabled: false }
  const controller = new MemberListController()
  controller.membersUrlValue = '/api/studios/1/members'
  controller.membersGeneration = 1
  controller.element = { dataset: { transError: 'Load failed' } }
  Object.defineProperty(controller, 'loadMoreTarget', { get: () => loadMoreTarget })

  globalThis.fetch = async () => ({ ok: false, status: 500 })
  await controller.loadMoreMembers()
  assert.equal(loadMoreTarget.disabled, false)

  globalThis.fetch = async () => {
    throw new Error('Network error')
  }
  await controller.loadMoreMembers()
  assert.equal(loadMoreTarget.disabled, false)

  assert.deepEqual(snackbars, [
    ['#share-snackbar', 'Load failed', 5000],
    ['#share-snackbar', 'Load failed', 5000],
  ])
})

test('promote and ban dialogs use the translated texts of the page', async () => {
  globalThis.__swalResult = { isConfirmed: false }
  const controller = new MemberListController()
  controller.element = {
    dataset: {
      transPromoteMember: 'Mitglied zum Admin befördern',
      transBanMember: 'Mitglied aus dem Studio verbannen',
      transCancel: 'Abbrechen',
    },
  }
  const dialogTexts = () => {
    const { title, confirmButtonText, cancelButtonText } = globalThis.__swalOptions
    return [title, confirmButtonText, cancelButtonText]
  }

  await controller.promoteMemberToAdmin({ currentTarget: { dataset: {} } })
  assert.deepEqual(dialogTexts(), [
    'Mitglied zum Admin befördern',
    'Mitglied zum Admin befördern',
    'Abbrechen',
  ])

  await controller.banUserFromStudio({ currentTarget: { dataset: {} } })
  assert.deepEqual(dialogTexts(), [
    'Mitglied aus dem Studio verbannen',
    'Mitglied aus dem Studio verbannen',
    'Abbrechen',
  ])
})

test('double-clicking a member action opens one dialog and cancelling restores focus', async () => {
  globalThis.__swalResult = { isConfirmed: false, isDismissed: true }
  const controller = new MemberListController()
  controller.element = { dataset: {} }
  let menuButtonFocused = false
  const menuButton = {
    focus() {
      menuButtonFocused = true
    },
  }
  const button = {
    disabled: false,
    isConnected: true,
    dataset: {},
    closest: (selector) =>
      selector === '.member__list-entry__admin-buttons'
        ? {
            querySelector: (child) => (child === 'md-icon-button' ? menuButton : null),
          }
        : null,
  }

  const first = controller.promoteMemberToAdmin({ currentTarget: button })
  assert.equal(button.disabled, true)
  const second = controller.promoteMemberToAdmin({ currentTarget: button })

  await Promise.all([first, second])
  globalThis.__swalOptions.didClose()

  assert.equal(button.disabled, false)
  assert.equal(menuButtonFocused, true)
})
