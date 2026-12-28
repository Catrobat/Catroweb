import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const module = (source) => ({
  url: `data:text/javascript,${encodeURIComponent(source)}`,
  format: 'module',
  shortCircuit: true,
})

const stubs = new Map([
  ['@hotwired/stimulus', 'export class Controller {}'],
  [
    'sweetalert2',
    // Confirm prompts have a title only; a message has a text.
    'export default { fire: async (options) => { if (options.text) globalThis.__dialogs.push(options.text); return { isConfirmed: true } } }',
  ],
])

// Resolve extensionless imports as Vite does, without web components. Dialogs and snackbars are recorded.
registerHooks({
  resolve(specifier, context, next) {
    if (stubs.has(specifier)) return module(stubs.get(specifier))
    if (specifier.startsWith('@material/')) return module('')
    if (specifier.endsWith('/Snackbar')) {
      return module(
        'export const SnackbarDuration = {}; export function showSnackbar(_id, text) { globalThis.__snackbars.push(text) }',
      )
    }
    const path = /^\.\.?\//.test(specifier) && !/\.m?js$/.test(specifier) ? '.js' : ''
    const resolved = next(specifier + path, context)
    return resolved.url.includes('/assets/') ? { ...resolved, format: 'module' } : resolved
  },
})

const header = {
  dataset: { transAccountNotVerified: 'Verify', transAccountSuspended: 'Suspended' },
}
globalThis.document = {
  getElementById: (id) => (id === 'studio-header' ? header : null),
}

const { default: CommentController } = await import(
  '../../assets/controllers/studio/comment_controller.js'
)
const { default: JoinRequestsController } = await import(
  '../../assets/controllers/studio/join-requests_controller.js'
)
const { default: MemberListController } = await import(
  '../../assets/controllers/studio/member-list_controller.js'
)
const { default: ProjectListController } = await import(
  '../../assets/controllers/studio/project-list_controller.js'
)

const controller = (Controller, properties) =>
  Object.assign(new Controller(), { element: { dataset: {} } }, properties)

const button = () => ({ disabled: false, dataset: { url: '/url', errorMessage: 'Action failed' } })

// Each write request a studio controller sends, with the message it shows when the account is not the reason.
const actions = {
  'posting a comment': [
    'Failed to post comment.',
    () =>
      controller(CommentController, {
        hasMessageInputTarget: true,
        messageInputTarget: { value: 'Hello' },
      }).sendComment(),
  ],
  'deleting a comment': [
    'Failed to remove comment.',
    () => controller(CommentController, { deleteUrlValue: '/url' }).deleteComment('1'),
  ],
  'accepting a join request': [
    'Something went wrong. Please try again.',
    () =>
      controller(JoinRequestsController, { pendingActions: new Set() })._handleAction(
        '1',
        'accept',
      ),
  ],
  'removing a ban': [
    undefined,
    () => controller(MemberListController).unbanMember({ currentTarget: button() }),
  ],
  'banning a member': [
    'Action failed',
    () => controller(MemberListController).banUserFromStudio({ currentTarget: button() }),
  ],
  'adding projects': [
    'Failed to add projects.',
    () =>
      controller(ProjectListController, { batchAddProjectsUrlValue: '/url' }).batchAddProjects([
        '1',
      ]),
  ],
  'removing a project': [
    'Failed to remove project.',
    () => controller(ProjectListController, { removeProjectUrlValue: '/url' }).removeProject('1'),
  ],
}

const refusal = (message) =>
  new Response(message ? JSON.stringify({ error: { message } }) : null, { status: 403 })

test.beforeEach(() => {
  globalThis.__dialogs = []
  globalThis.__snackbars = []
})

for (const [name, [fallback, run]] of Object.entries(actions)) {
  test(`${name} says that the account is suspended`, async () => {
    globalThis.fetch = async () => refusal('Your account has been suspended.')

    await run()

    assert.deepEqual(globalThis.__dialogs, ['Suspended'])
    assert.deepEqual(globalThis.__snackbars, [])
  })

  // Removing a ban has no default text of its own, the page always passes one.
  if (fallback) {
    test(`${name} keeps its own message for a missing permission`, async () => {
      globalThis.fetch = async () => refusal()

      await run()

      assert.deepEqual(globalThis.__dialogs, [fallback])
    })
  }
}
