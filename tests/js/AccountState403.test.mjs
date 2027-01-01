import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'

const module = (source) => ({
  url: `data:text/javascript,${encodeURIComponent(source)}`,
  format: 'module',
  shortCircuit: true,
})

// Resolve extensionless imports as Vite does, without styles and web components. Dialogs are recorded.
registerHooks({
  resolve(specifier, context, next) {
    if (specifier === 'sweetalert2') {
      return module('export default { fire: async (options) => globalThis.onDialog(options) }')
    }
    if (specifier.endsWith('.css') || specifier.endsWith('/TextField')) return module('')
    const path = /^\.\.?\//.test(specifier) && !/\.m?js$/.test(specifier) ? '.js' : ''
    const resolved = next(specifier + path, context)
    return resolved.url.includes('/assets/') ? { ...resolved, format: 'module' } : resolved
  },
})

const refusal = (message) =>
  new Response(message ? JSON.stringify({ error: { message } }) : '', { status: 403 })

let dialogs
let answer
const elements = {}
globalThis.onDialog = (options) => {
  dialogs.push(options)
  return { isConfirmed: true }
}
globalThis.globalConfiguration = {
  messages: { completeRegistrationText: 'Register', parentalConsentText: 'Ask a parent' },
}
globalThis.fetch = async (url, options) => answer(url, options)

const page = {}
globalThis.window = { location: {} }
globalThis.document = {
  documentElement: {},
  addEventListener: (type, listener) => {
    page[type] = listener
  },
  createElement: () => ({ append() {}, setAttribute() {}, addEventListener() {} }),
  getElementById: (id) => elements[id] ?? null,
  querySelector: (selector) => elements[selector] ?? null,
}
test.beforeEach(() => {
  dialogs = []
  for (const key of Object.keys(elements)) delete elements[key]
  elements['js-api-routing'] = { dataset: { baseUrl: '', index: 'app' } }
})

const { handleAccountState403 } = await import('../../assets/Security/AccountStateErrorHandler.js')

for (const [message, text] of [
  ['Please complete your registration.', 'Register'],
  ['Email verification required.', 'Verify'],
  ['Parental consent is required for users under 14.', 'Ask a parent'],
  ['Your account has been suspended.', 'Suspended'],
  ['Something else', 'Not allowed'],
  [null, 'Not allowed'],
]) {
  test(`a 403 with "${message}" shows "${text}"`, async () => {
    const translations = { unverified: 'Verify', suspended: 'Suspended', error: 'Error' }
    await handleAccountState403(refusal(message), translations, 'Not allowed')
    assert.equal(dialogs[0].text, text)
  })
}

test('a refused save shows the reason and keeps the project editor open', async () => {
  const { ProjectEditorModel } = await import('../../assets/Project/ProjectEditorModel.js')
  document.readyState = 'loading'
  elements['edit-text-ui'] = { dataset: { transError: 'Error' } }
  elements['.js-project'] = { dataset: { transAccountNotVerified: 'Verify' } }
  answer = () => refusal('Email verification required.')
  const editor = new ProjectEditorModel(1, [
    {
      collectChanges: () => ({ name: 'New' }),
      fetchText: async () => {},
      areChangesSaved: () => false,
    },
  ])
  const calls = []
  editor.setOnReload(() => calls.push('reload'))
  editor.setOnClose(() => calls.push('close'))
  editor.setOnButtonEnabled(() => {})
  editor.show('default')

  await editor.save()

  assert.deepEqual(calls, [])
  assert.equal(dialogs[0].text, 'Verify')
  assert.equal(window.location.href, undefined)
})

test('joining with a code tells a banned user from an unverified one', async () => {
  let submit
  const error = { style: {} }
  elements['studio-join-with-code-form'] = {
    dataset: { transBanned: 'Banned', transAccountNotVerified: 'Verify' },
    querySelector: () => ({ value: 'CODE' }),
    addEventListener: (_type, listener) => {
      submit = () => listener({ preventDefault() {} })
    },
  }
  elements['studio-join-with-code-error'] = error
  elements['studio-join-with-code-submit'] = {}
  elements['#app-language'] = { dataset: { appLanguage: 'en' } }
  await import('../../assets/Studio/JoinWithCodePage.js')

  answer = () => refusal('Email verification required.')
  await submit()
  assert.equal(error.textContent, 'Verify')

  answer = () => refusal()
  await submit()
  assert.equal(error.textContent, 'Banned')
  assert.equal(elements['studio-join-with-code-submit'].disabled, false)
})

for (const [action, confirmText] of [
  ['leave', 'Leave'],
  ['cancel-request', 'Cancel request'],
]) {
  test(`a pending profile studio ${action} blocks a second request`, async () => {
    let click
    elements['.js-profile-studios'] = {
      dataset: {
        transLeaveConfirm: 'Leave',
        transCancel: 'Cancel',
        transCancelRequest: 'Cancel request',
        transAccountSuspended: 'Suspended',
      },
    }
    elements['studio-cards'] = {
      after() {},
      addEventListener: (_type, listener) => {
        click = listener
      },
    }
    elements['no-studios'] = { classList: { add() {}, remove() {} } }
    const pending = Promise.withResolvers()
    const started = Promise.withResolvers()
    let deleteCalls = 0
    answer = async (_url, options) => {
      if (options.method !== 'DELETE') return Response.json({ data: [] })
      deleteCalls++
      started.resolve()
      await pending.promise
      return refusal('Your account has been suspended.')
    }

    await import(`../../assets/User/ProfileStudios.js?action=${action}`)
    page.DOMContentLoaded()
    await setImmediate()

    const button = { dataset: { action, studioId: '1' }, closest: () => null }
    const clickAction = () =>
      click({
        target: { closest: (selector) => (selector === '[data-action]' ? button : null) },
        preventDefault() {},
        stopPropagation() {},
      })

    const firstClick = clickAction()
    await started.promise
    const secondClick = clickAction()
    await setImmediate()
    pending.resolve()
    await Promise.all([firstClick, secondClick])

    assert.equal(deleteCalls, 1)
    assert.equal(dialogs.length, 2)
    assert.equal(dialogs[0].confirmButtonText, confirmText)
    assert.equal(dialogs[0].cancelButtonText, 'Cancel')
    assert.equal(dialogs[1].text, 'Suspended')
    assert.equal(button.disabled, false)
  })
}
