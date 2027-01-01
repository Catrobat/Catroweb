import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { registerHooks } from 'node:module'
import test from 'node:test'
import { setImmediate, setTimeout as sleep } from 'node:timers/promises'
import { runInNewContext } from 'node:vm'

const module = (source) => ({
  url: `data:text/javascript,${encodeURIComponent(source)}`,
  format: 'module',
  shortCircuit: true,
})

// Resolve extensionless imports as Vite does. Dialogs are recorded.
registerHooks({
  resolve(specifier, context, next) {
    if (specifier === 'sweetalert2') {
      return module('export default { fire: async (options) => globalThis.onDialog(options) }')
    }
    const path = /^\.\.?\//.test(specifier) && !/\.m?js$/.test(specifier) ? '.js' : ''
    const resolved = next(specifier + path, context)
    return resolved.url.includes('/assets/') ? { ...resolved, format: 'module' } : resolved
  },
})

let dialogs
let snackbars
let answer
globalThis.onDialog = (options) => {
  if (options.text) dialogs.push(options.text)
  return { isConfirmed: true }
}
globalThis.globalConfiguration = { messages: {} }
globalThis.window = { fetch: async () => answer() }

const { handleAccountState403 } = await import('../../assets/Security/AccountStateErrorHandler.js')
const { ApiDeleteFetch, ApiPatchFetch } = await import('../../assets/Api/ApiHelper.js')
const { withDisabledButton } = await import('../../assets/Components/PendingButton.js')

const read = (path) =>
  readFileSync(new URL(`../../assets/${path}`, import.meta.url), 'utf8').replace(
    /^import .*$/gm,
    '',
  )

const accountTexts = { transAccountNotVerified: 'Verify', transAccountSuspended: 'Suspended' }

const element = (properties = {}) => ({
  style: {},
  classList: { add() {}, remove() {} },
  addEventListener(type, listener) {
    this[`on${type}`] = listener
  },
  ...properties,
})

const pageContext = (document) => ({
  document,
  window: globalThis.window,
  fetch: globalThis.window.fetch,
  globalConfiguration: { environment: 'prod', messages: { unspecifiedErrorText: 'Error' } },
  handleAccountState403,
  withDisabledButton,
  showSnackbar: (_id, text) => snackbars.push(text),
  SnackbarDuration: {},
  prepareImageFileForUpload: async (file) => ({ ok: true, file }),
  readFileAsDataUrl: async (file) => file,
  updatePictureSources() {},
})

// A click opens a file picker. Returns the function that picks an image in it.
function fileUpload(context, button) {
  let input
  context.document.body = { appendChild() {} }
  context.document.createElement = () => {
    input = element({ remove() {}, click() {} })
    return input
  }
  return async () => {
    button.onclick()
    input.files = ['image']
    await input.onchange()
    await setImmediate()
  }
}

function profilePage(extra = {}) {
  const avatar = element({
    appendChild() {},
    getElementsByClassName: () => [],
    querySelector: () => null,
  })
  const elements = {
    'profile-loading-spinner-template': { content: { cloneNode() {}, children: [{}] } },
    'js-api-routing': { dataset: { index: '' } },
    ...extra,
  }
  const context = {
    ...pageContext({
      addEventListener() {},
      getElementById: (id) => elements[id] ?? null,
      getElementsByClassName: () => [avatar],
      querySelector: (selector) =>
        selector === '.js-profile-studios'
          ? { dataset: accountTexts }
          : selector.startsWith('.swal2')
            ? { style: {} }
            : null,
    }),
    myProfileConfiguration: {
      messages: { unspecifiedErrorText: 'Error', profilePictureInvalid: 'Invalid picture' },
      userSettings: { deleteAccount: { confirmationText: 'a\nb\nc\nd\ne' } },
    },
    ApiPatchFetch,
    ApiDeleteFetch,
    ConfirmDialog: { fire: async () => ({ value: true }) },
  }
  // A dynamic import is not available in a bare context.
  const source = read('User/MyProfilePage.js').replace(
    "await import('sweetalert2')",
    '{ default: ConfirmDialog }',
  )
  const profile = runInNewContext(`${source}\nnew OwnProfile('')`, context)
  return { avatar, context, profile }
}

function deleteDocsComment() {
  const source = read('controllers/docs/comments_controller.js').replace(
    'export default class',
    'class DocsComments',
  )
  const controller = runInNewContext(`${source}\nnew DocsComments()`, {
    ...pageContext(),
    Controller: class {},
  })
  controller.commentsUrlValue = '/api/comments'
  controller.element = {
    dataset: { transUnverified: 'Verify', transSuspended: 'Suspended', transError: 'Error' },
  }
  // A refused delete leaves the comment alone, so it needs no element.
  return controller.deleteComment('1', null)
}

// Every write of these pages that a suspended account can try.
const actions = {
  'saving the profile': async () => {
    profilePage().profile.updateProfile({}, assert.fail, () => {})
  },
  'uploading a profile picture': async () => {
    const { avatar, context, profile } = profilePage()
    profile.initProfilePictureChange()
    await fileUpload(context, avatar)()
  },
  'deleting the account': async () => {
    const button = element()
    profilePage({ 'btn-delete-account': button }).profile.initDeleteAccount()
    await button.onclick()
  },
  'changing a project thumbnail': async () => {
    const button = element()
    const elements = {
      'change-project-thumbnail-button': button,
      'upload-image-spinner': element(),
    }
    const context = {
      ...pageContext({ getElementById: (id) => elements[id] ?? null }),
      baseUrl: '',
      projectConfiguration: { messages: { screenshotInvalid: 'Invalid screenshot' } },
      projectElement: { dataset: { projectId: '1', ...accountTexts } },
    }
    const upload = fileUpload(context, button)
    const [source] = read('Project/ProjectPage.js').match(
      /^function initProjectScreenshotUpload\(\) \{.*?^\}/ms,
    )
    runInNewContext(`${source}\ninitProjectScreenshotUpload()`, context)
    await upload()
  },
  'creating a studio': async () => {
    const save = element()
    const form = element({
      dataset: { ...accountTexts, transError: 'Error' },
      reportValidity: () => true,
      querySelector: () => ({ value: '' }),
    })
    const elements = {
      'top-app-bar__btn-save': save,
      'studio-create-form': form,
      'js-api-routing': { dataset: { baseUrl: '' } },
    }
    runInNewContext(read('Studio/CreatePage.js'), {
      ...pageContext({
        addEventListener: (_type, listener) => listener(),
        getElementById: (id) => {
          elements[id] ??= element()
          return elements[id]
        },
      }),
      AcceptLanguage: class {
        get() {}
      },
      FormData,
    })
    save.onclick({ preventDefault() {} })
  },
  'deleting a docs comment': deleteDocsComment,
}

const refusal = (message) =>
  new Response(message ? JSON.stringify({ error: { message } }) : null, { status: 403 })

// The dialog comes after the answer is read and the dialog library is loaded.
async function dialog() {
  for (let attempt = 0; attempt < 200 && dialogs.length === 0; attempt++) await sleep(5)
}

test.beforeEach(() => {
  dialogs = []
  snackbars = []
})

for (const [name, run] of Object.entries(actions)) {
  test(`${name} says that the account is suspended`, async () => {
    answer = () => refusal('Your account has been suspended.')

    await run()
    await dialog()

    assert.deepEqual(dialogs, ['Suspended'])
    assert.deepEqual(snackbars, [])
  })

  test(`${name} shows the general error for a missing permission`, async () => {
    answer = () => refusal()

    await run()
    await dialog()

    assert.deepEqual(dialogs, ['Error'])
  })
}

test('deleting a docs comment says that the email is not verified', async () => {
  answer = () => refusal('Email verification required.')

  await deleteDocsComment()
  await dialog()

  assert.deepEqual(dialogs, ['Verify'])
  assert.deepEqual(snackbars, [])
})
