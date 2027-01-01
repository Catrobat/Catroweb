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
        remove() {
          this.removed = true
        },
        click() {
          picked.push(this)
        },
        addEventListener(type, listener) {
          this[`on${type}`] = listener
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

function openStudioPage(elements = {}) {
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
    ...elements,
  })
  const covers = []
  const messages = []
  page.context.document.querySelector = (selector) =>
    selector === '#studio-img-container img' ? {} : null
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
    updatePictureSources: (_image, cover) => covers.push(cover),
  })
  return { covers, input, messages, page, upload: () => change({ preventDefault() {} }) }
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

test('the same studio cover can be chosen again after a failed upload', async () => {
  const { input, page, upload } = openStudioPage()
  input.value = 'cover.png'

  upload()
  await setImmediate()
  assert.equal(input.value, 'cover.png', 'the selection stays during the upload')

  page.uploads[0].reject(new Error('Offline'))
  await setImmediate()
  assert.equal(input.value, '', 'a file input fires no change event for the file it still holds')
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

test('an uploaded studio cover replaces the old one', async () => {
  const { covers, messages, page, upload } = openStudioPage()

  upload()
  await setImmediate()
  page.uploads[0].resolve(Response.json({ cover: 'new' }))
  await setImmediate()
  await setImmediate()
  assert.deepEqual(covers, ['new'])
  assert.deepEqual(messages, [])
})

for (const status of [200, 422]) {
  for (const body of ['<html>Bad gateway</html>', 'null']) {
    test(`a studio cover upload answered with ${status} and ${body} shows an error`, async () => {
      const { input, messages, page, upload } = openStudioPage()

      upload()
      await setImmediate()
      page.uploads[0].resolve(new Response(body, { status }))
      await setImmediate()
      await setImmediate()
      assert.deepEqual(messages, ['Oops, something did not work. Please try again!'])
      assert.equal(input.disabled, false)
    })
  }
}

for (const body of ['<html>Bad gateway</html>', 'null', '{}']) {
  test(`studio invites answered with ${body} show an error`, async () => {
    let open
    const { messages, page } = openStudioPage({
      'studio-invites': { dataset: { transError: 'Error' } },
      'studio-admin-settings-modal': {
        dataset: { studioId: '1' },
        addEventListener: (_type, listener) => {
          open = listener
        },
      },
    })

    open()
    page.uploads[0].resolve(new Response(body))
    await setImmediate()
    await setImmediate()
    assert.deepEqual(messages, ['Error'])
  })
}

for (const name of ['profile picture', 'project screenshot']) {
  test(`cancelling a ${name} picker removes its input without uploading`, async () => {
    const button = clickable({
      appendChild() {},
      getElementsByClassName: () => [],
      querySelector: () => null,
    })
    const page = makePage({
      avatar: button,
      'change-project-thumbnail-button': button,
      'upload-image-spinner': { classList },
      'profile-loading-spinner-template': { content: { cloneNode() {}, children: [{}] } },
    })
    if (name === 'profile picture') {
      runInNewContext(
        `${read('User/MyProfilePage.js')}\nnew OwnProfile('').initProfilePictureChange()`,
        {
          ...page.context,
          myProfileConfiguration: { messages: {} },
        },
      )
    } else {
      const [upload] = read('Project/ProjectPage.js').match(
        /^function initProjectScreenshotUpload\(\) \{.*?^\}/ms,
      )
      runInNewContext(`${upload}\ninitProjectScreenshotUpload()`, {
        ...page.context,
        baseUrl: '',
        projectConfiguration: { messages: {} },
        projectElement: { dataset: { projectId: '1' } },
      })
    }
    button.click()
    const cancelled = page.picked[0]
    cancelled.oncancel?.()
    assert.equal(cancelled.removed, true)
    assert.equal(page.uploads.length, 0)
    button.click()
    assert.equal(page.picked.length, 2)
    await page.choose('valid')
    assert.equal(page.picked[1].removed, true)
    assert.equal(page.uploads.length, 1)
    page.uploads[0].resolve({ status: 204 })
    await setImmediate()
  })
}
