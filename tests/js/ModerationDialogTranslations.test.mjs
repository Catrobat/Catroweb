import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const module = (source) => ({
  url: `data:text/javascript,${encodeURIComponent(source)}`,
  format: 'module',
  shortCircuit: true,
})

// Resolve extensionless imports as Vite does, without web components.
registerHooks({
  resolve(specifier, context, next) {
    if (specifier === 'sweetalert2') return module('export default globalThis.dialogLibrary')
    if (specifier.startsWith('@material/')) return module('')
    const path = /^\.\.?\//.test(specifier) && !/\.m?js$/.test(specifier) ? '.js' : ''
    const resolved = next(specifier + path, context)
    return resolved.url.includes('/assets/') ? { ...resolved, format: 'module' } : resolved
  },
})

let dialogs
let validationMessages
globalThis.dialogLibrary = {
  fire: (options) => dialogs.push(options),
  getPopup: () => ({
    querySelector: (selector) => ({ value: selector === '#report-category-value' ? 'spam' : '' }),
  }),
  showValidationMessage: (message) => validationMessages.push(message),
}
globalThis.globalConfiguration = { messages: { okayButtonText: 'Verstanden' } }
globalThis.sessionStorage = { getItem: () => null, setItem() {}, removeItem() {} }
globalThis.document = { getElementById: () => ({ value: '  ' }) }
globalThis.fetch = async () => new Response(null, { status: 201 })

const { showReportDialog } = await import('../../assets/Moderation/ReportDialog.js')
const { showAppealDialog } = await import('../../assets/Moderation/AppealDialog.js')

test.beforeEach(() => {
  dialogs = []
  validationMessages = []
})

test('the confirmation of a sent report has the translated button', async () => {
  await showReportDialog({
    contentType: 'project',
    contentId: '1',
    apiUrl: '/report',
    isLoggedIn: true,
    translations: { success: 'Gemeldet' },
  })
  assert.equal(await dialogs[0].preConfirm(), true)
  assert.equal(dialogs[1].text, 'Gemeldet')
  assert.equal(dialogs[1].confirmButtonText, 'Verstanden')
})

test('an appeal without a reason is refused with the translated message', async () => {
  await showAppealDialog({ apiUrl: '/appeal', translations: { reasonRequired: 'Grund fehlt' } })
  assert.equal(dialogs[0].preConfirm(), false)
  assert.deepEqual(validationMessages, ['Grund fehlt'])
})
