import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'
import { runInNewContext } from 'node:vm'

import { extractFieldErrors } from '../../assets/Api/ResponseHelper.js'

const read = (path) =>
  readFileSync(new URL(`../../assets/${path}`, import.meta.url), 'utf8').replace(
    /^import .*$/gm,
    '',
  )

const classList = { add() {}, remove() {} }

// A page on which a click opens a file picker. `picked` holds the inputs of all pickers opened so far.
function makePage(elements) {
  const picked = []
  const uploads = []
  const fetch = () => {
    const upload = Promise.withResolvers()
    uploads.push(upload)
    return upload.promise
  }
  const context = {
    globalConfiguration: { environment: 'prod' },
    prepareImageFileForUpload: async (file) => ({ ok: file !== 'broken', file }),
    readFileAsDataUrl: async (file) => file,
    updatePictureSources() {},
    showSnackbar() {},
    SnackbarDuration: {},
    window: { fetch },
    fetch,
    document: {
      addEventListener() {},
      body: { appendChild() {} },
      createElement: () => ({
        style: {},
        remove() {},
        click() {
          picked.push(this)
        },
        addEventListener(_type, listener) {
          this.onchange = listener
        },
      }),
      getElementById: (id) => elements[id] ?? null,
      getElementsByClassName: () => [elements.avatar],
      querySelector: () => null,
    },
  }
  const choose = async (file) => {
    const input = picked.at(-1)
    input.files = [file]
    input.onchange()
    await setImmediate()
  }
  return { choose, context, picked, uploads }
}

function clickable(properties = {}) {
  return {
    classList,
    addEventListener(_type, listener) {
      this.click = listener
    },
    ...properties,
  }
}

async function assertOneUploadAtATime(button, { choose, picked, uploads }) {
  button.click()
  await choose('large')
  button.click()
  assert.equal(picked.length, 1, 'no new image can be chosen during the upload')

  uploads[0].resolve({ status: 204 })
  await setImmediate()
  button.click()
  assert.equal(picked.length, 2, 'the next image can be chosen after the upload')
  await choose('broken')
  button.click()
  assert.equal(picked.length, 3, 'the next image can be chosen after an invalid one')
  await choose('small')
  assert.equal(uploads.length, 2)
}

test('a project screenshot is uploaded before the next one can be chosen', async () => {
  const button = clickable()
  const page = makePage({
    'change-project-thumbnail-button': button,
    'upload-image-spinner': { classList },
  })
  const [upload] = read('Project/ProjectPage.js').match(
    /^function initProjectScreenshotUpload\(\) \{.*?^\}/ms,
  )
  runInNewContext(`${upload}\ninitProjectScreenshotUpload()`, {
    ...page.context,
    baseUrl: '',
    projectConfiguration: { messages: {} },
    projectElement: { dataset: { projectId: '1' } },
  })

  await assertOneUploadAtATime(button, page)
})

test('a profile picture is uploaded before the next one can be chosen', async () => {
  const avatar = clickable({
    appendChild() {},
    getElementsByClassName: () => [],
    querySelector: () => null,
  })
  const page = makePage({
    avatar,
    'profile-loading-spinner-template': { content: { cloneNode() {}, children: [{}] } },
  })
  runInNewContext(
    `${read('User/MyProfilePage.js')}\nnew OwnProfile('').initProfilePictureChange()`,
    { ...page.context, myProfileConfiguration: { messages: {} } },
  )

  await assertOneUploadAtATime(avatar, page)
})

function openStudioPage() {
  const input = { files: ['large'], disabled: false }
  let change
  const page = makePage({
    'std-header': input,
    'std-header-form': {
      addEventListener: (_type, listener) => {
        change = listener
      },
    },
    'studio-id': { value: '1' },
    'js-api-routing': { dataset: { baseUrl: '' } },
  })
  const messages = []
  runInNewContext(read('Studio/StudioDetailPage.js'), {
    ...page.context,
    app: { register() {} },
    ActivityListController: null,
    CommentController: null,
    JoinRequestsController: null,
    MemberListController: null,
    ProjectListController: null,
    AcceptLanguage: class {
      get() {}
    },
    FormData,
    console: { error() {} },
    isAllowedCoverType: () => true,
    exceedsMaxSize: () => false,
    extractFieldErrors,
    showSnackbar: (_id, message) => messages.push(message),
  })
  return { input, messages, page, upload: () => change({ preventDefault() {} }) }
}

test('a studio cover is uploaded before the next one can be chosen', async () => {
  const { input, page, upload } = openStudioPage()

  upload()
  await setImmediate()
  assert.equal(page.uploads.length, 1)
  assert.equal(input.disabled, true)

  page.uploads[0].reject(new Error('Offline'))
  await setImmediate()
  assert.equal(input.disabled, false)
})

test('a studio cover the server refuses shows its message, not the raw response', async () => {
  const { messages, page, upload } = openStudioPage()

  upload()
  await setImmediate()
  const details = [{ field: 'image_file', message: 'Image file type invalid' }]
  page.uploads[0].resolve(Response.json({ error: { details } }, { status: 422 }))
  await setImmediate()
  await setImmediate()
  assert.deepEqual(messages, ['Image file type invalid'])
})
