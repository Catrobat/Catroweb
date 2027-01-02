import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

// The stylesheet import is resolved by Vite only.
const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === './ProjectUpload.css') {
      return { url: 'data:text/javascript,', format: 'module', shortCircuit: true }
    }
    return { ...next(specifier, context), format: 'module' }
  },
})

let initialize
globalThis.document = {
  addEventListener(event, callback) {
    assert.equal(event, 'DOMContentLoaded')
    initialize = callback
  },
}
await import('../../assets/Project/ProjectUploadPage.js')
delete globalThis.document
hooks.deregister()

function createElement() {
  const events = new Map()
  const classes = new Set()
  return {
    style: {},
    files: [],
    disabled: false,
    textContent: '',
    classList: {
      add: (name) => classes.add(name),
      remove: (name) => classes.delete(name),
      contains: (name) => classes.has(name),
    },
    addEventListener: (event, callback) => events.set(event, callback),
    querySelector: () => null,
    focus() {},
    fire: (event, data = {}) => events.get(event)({ preventDefault() {}, ...data }),
  }
}

// Every upload hangs on its first request until the test answers it.
function createPage(t) {
  const elements = new Map()
  const element = (id) => {
    if (!elements.has(id)) elements.set(id, createElement())
    return elements.get(id)
  }
  globalThis.document = {
    querySelector: () => ({ dataset: { apiUrl: '/api/projects' } }),
    getElementById: element,
  }
  const originalFetch = globalThis.fetch
  const answers = []
  globalThis.fetch = () => new Promise((resolve) => answers.push(resolve))
  t.after(() => {
    delete globalThis.document
    globalThis.fetch = originalFetch
  })
  initialize()

  return {
    dropZone: element('upload-drop-zone'),
    fileInput: element('upload-file-input'),
    fileInfo: element('upload-file-info'),
    fileName: element('upload-file-name'),
    remove: element('upload-file-remove'),
    submit: element('upload-submit'),
    error: element('upload-error'),
    errorText: element('upload-error-text'),
    success: element('upload-success'),
    answers,
    choose(name) {
      const input = element('upload-file-input')
      if (input.value === name) return
      input.value = name
      input.files = [new File(['x'], name)]
      input.fire('change')
    },
    drop(name) {
      element('upload-drop-zone').fire('drop', { dataTransfer: { files: [new File(['x'], name)] } })
    },
  }
}

test('choosing or dropping a file during an upload does not start a second one', (t) => {
  const page = createPage(t)
  page.choose('first.catrobat')
  page.submit.fire('click')
  assert.equal(page.answers.length, 1)
  assert.equal(page.fileInput.disabled, true)

  for (const pick of [page.choose, page.drop]) {
    pick('second.catrobat')
    assert.match(page.fileName.textContent, /^first\.catrobat/)
    assert.equal(page.submit.disabled, true)
  }
  page.dropZone.fire('dragover')
  assert.equal(page.dropZone.classList.contains('drag-over'), false)

  page.submit.fire('click')
  assert.equal(page.answers.length, 1)
})

test('another file can be uploaded once the running upload has failed', async (t) => {
  const page = createPage(t)
  page.choose('first.catrobat')
  page.submit.fire('click')
  page.answers[0]({ ok: false, status: 422, json: async () => ({}) })
  await new Promise((resolve) => setImmediate(resolve))
  assert.equal(page.fileInput.disabled, false)

  page.drop('second.catrobat')
  assert.match(page.fileName.textContent, /^second\.catrobat/)
  assert.equal(page.submit.disabled, false)
  page.submit.fire('click')
  assert.equal(page.answers.length, 2)
})

test('a .CATROBAT file can be selected and uploaded', (t) => {
  const page = createPage(t)
  page.choose('My Project.CATROBAT')
  assert.equal(page.submit.disabled, false)
  page.submit.fire('click')
  assert.equal(page.answers.length, 1)
})

test('invalid replacement clears the previously selected upload', (t) => {
  const page = createPage(t)
  page.choose('first.catrobat')
  page.drop('invalid.txt')

  assert.equal(page.submit.disabled, true)
  assert.equal(page.submit.style.display, 'none')
  page.submit.fire('click')
  assert.equal(page.answers.length, 0)

  page.choose('second.catrobat')
  assert.equal(page.submit.disabled, false)
  page.submit.fire('click')
  assert.equal(page.answers.length, 1)
})

test('removing the selected file clears the upload and restores focus', (t) => {
  const page = createPage(t)
  const focus = t.mock.method(page.fileInput, 'focus')
  page.choose('first.catrobat')
  page.remove.fire('click')

  assert.equal(page.fileInput.value, '')
  assert.equal(page.fileInfo.style.display, 'none')
  assert.equal(page.submit.style.display, 'none')
  assert.equal(page.submit.disabled, true)
  assert.equal(focus.mock.callCount(), 1)
  page.submit.fire('click')
  assert.equal(page.answers.length, 0)
})

test('the same file can be selected again after removal', (t) => {
  const page = createPage(t)
  page.choose('first.catrobat')
  page.remove.fire('click')
  assert.equal(page.fileInfo.style.display, 'none')

  page.choose('first.catrobat')
  assert.equal(page.fileInfo.style.display, 'flex')
  assert.equal(page.submit.disabled, false)
  page.submit.fire('click')
  assert.equal(page.answers.length, 1)
})

test('remove is disabled during upload and clears the error after failure', async (t) => {
  const page = createPage(t)
  page.choose('first.catrobat')
  page.submit.fire('click')
  assert.equal(page.remove.disabled, true)

  page.answers[0]({ ok: false, status: 422, json: async () => ({}) })
  await new Promise((resolve) => setImmediate(resolve))
  assert.equal(page.remove.disabled, false)
  assert.equal(page.error.style.display, 'flex')
  page.remove.fire('click')
  assert.equal(page.error.style.display, 'none')
})

test('the server is asked for its messages in the site language', async (t) => {
  const page = createPage(t)
  document.getElementById('app-language').dataset = { appLanguage: 'de_DE' }
  const requests = []
  globalThis.fetch = async (url, options) => {
    requests.push({ method: options.method, language: options.headers['Accept-Language'] })
    return url.endsWith('/uploads')
      ? { ok: true, json: async () => ({ id: 'abc', total_chunks: 0 }) }
      : { ok: false, status: 422, json: async () => ({}) }
  }
  page.choose('broken.catrobat')
  page.submit.fire('click')
  await new Promise((resolve) => setImmediate(resolve))

  // Starting, completing and discarding the upload.
  assert.deepEqual(requests, [
    { method: 'POST', language: 'de_DE' },
    { method: 'POST', language: 'de_DE' },
    { method: 'DELETE', language: 'de_DE' },
  ])
})

function mockUpload(t, completionStatuses) {
  const requests = []
  let uploads = 0
  t.mock.method(globalThis, 'setTimeout', (callback) => setImmediate(callback))
  const originalXhr = globalThis.XMLHttpRequest
  globalThis.XMLHttpRequest = class {
    upload = { addEventListener() {} }
    status = 204

    open(method, url) {
      requests.push([method, url])
    }

    addEventListener(event, callback) {
      if (event === 'load') this.onload = callback
    }

    setRequestHeader() {}

    send() {
      this.onload()
    }
  }
  t.after(() => {
    if (originalXhr === undefined) {
      delete globalThis.XMLHttpRequest
    } else {
      globalThis.XMLHttpRequest = originalXhr
    }
  })

  globalThis.fetch = async (url, { method }) => {
    requests.push([method, url])
    if (url.endsWith('/uploads')) {
      return Response.json({ id: `upload-${++uploads}`, total_chunks: 1, chunk_size: 1 })
    }
    if (method === 'DELETE') return new Response(null, { status: 204 })
    const status = completionStatuses.shift()
    if (status instanceof Response) return status
    if (status === 201) return Response.json({ project_id: 'project-1' }, { status })
    if (status === 404 || status === 429) return new Response(null, { status })
    return Response.json({ error: { type: 'upload_failed' } }, { status })
  }
  return requests
}

test('retrying a temporary completion failure reuses the uploaded chunks', async (t) => {
  const page = createPage(t)
  const requests = mockUpload(t, [500, 500, 500, 201])
  const complete = ['POST', '/api/projects/uploads/upload-1/complete']
  page.choose('project.catrobat')
  page.submit.fire('click')
  for (let retry = 0; retry < 3; retry++) {
    await new Promise((resolve) => setImmediate(resolve))
  }

  assert.equal(page.error.style.display, 'flex')
  assert.equal(page.submit.disabled, false)
  page.submit.fire('click')
  await new Promise((resolve) => setImmediate(resolve))

  assert.deepEqual(requests, [
    ['POST', '/api/projects/uploads'],
    ['POST', '/api/projects/uploads/upload-1/chunks/0'],
    complete,
    complete,
    complete,
    complete,
  ])
  assert.equal(page.error.style.display, 'none')
})

test('removing a file discards its retained upload session', async (t) => {
  const page = createPage(t)
  const requests = mockUpload(t, [500, 500, 500])
  page.choose('project.catrobat')
  page.submit.fire('click')
  for (let retry = 0; retry < 3; retry++) {
    await new Promise((resolve) => setImmediate(resolve))
  }

  assert.equal(
    requests.some(([method]) => method === 'DELETE'),
    false,
  )
  page.remove.fire('click')
  assert.deepEqual(requests.at(-1), ['DELETE', '/api/projects/uploads/upload-1'])
})

test('an expired upload session allows a fresh upload on the next retry', async (t) => {
  const page = createPage(t)
  const requests = mockUpload(t, [500, 500, 500, 404, 201])
  page.choose('project.catrobat')
  page.submit.fire('click')
  for (let retry = 0; retry < 3; retry++) {
    await new Promise((resolve) => setImmediate(resolve))
  }

  page.submit.fire('click')
  await new Promise((resolve) => setImmediate(resolve))
  assert.equal(page.error.style.display, 'flex')
  assert.equal(page.submit.disabled, false)

  page.submit.fire('click')
  await new Promise((resolve) => setImmediate(resolve))
  assert.deepEqual(requests.slice(-3), [
    ['POST', '/api/projects/uploads'],
    ['POST', '/api/projects/uploads/upload-2/chunks/0'],
    ['POST', '/api/projects/uploads/upload-2/complete'],
  ])
  assert.equal(page.error.style.display, 'none')
})

for (const [phase, firstResponses, pollRequests] of [
  ['completion', [429], []],
  [
    'background job polling',
    [Response.json({ id: 'job-1', type: 'project_upload', state: 'queued' }, { status: 202 }), 429],
    [['GET', '/api/jobs/job-1']],
  ],
]) {
  test(`a rate limit during ${phase} preserves the uploaded chunks for retry`, async (t) => {
    const page = createPage(t)
    const requests = mockUpload(t, [...firstResponses, 201])
    const complete = ['POST', '/api/projects/uploads/upload-1/complete']
    page.choose('project.catrobat')
    page.submit.fire('click')
    for (let turn = 0; turn < 3; turn++) {
      await new Promise((resolve) => setImmediate(resolve))
    }

    assert.equal(page.error.style.display, 'flex')
    assert.equal(page.errorText.textContent, 'Too many uploads.')
    assert.equal(page.submit.disabled, false)
    assert.deepEqual(requests, [
      ['POST', '/api/projects/uploads'],
      ['POST', '/api/projects/uploads/upload-1/chunks/0'],
      complete,
      ...pollRequests,
    ])

    page.submit.fire('click')
    await new Promise((resolve) => setImmediate(resolve))

    assert.deepEqual(requests.slice(-1), [complete])
    assert.equal(requests.length, 4 + pollRequests.length)
    assert.equal(page.success.style.display, 'block')
    assert.equal(page.error.style.display, 'none')
  })
}
