import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'
import { runInNewContext } from 'node:vm'

const source = readFileSync(new URL('../../assets/Project/Project.js', import.meta.url), 'utf8')
  .replace(/^import\s+(?:[^'"]*?\s+from\s+)?['"][^'"]+['"]/gm, '')
  .replace(/^export /gm, '')

function downloadButton(dataset = {}) {
  const listeners = new Map()
  return {
    dataset,
    addEventListener: (type, listener) => listeners.set(type, listener),
    click() {
      listeners.get('click')({ currentTarget: this })
    },
  }
}

function openProject() {
  const requests = []
  const savedFiles = []
  const download = downloadButton({ pathUrl: '/download', projectId: '42' })
  const cancel = downloadButton()
  const progress = { style: {} }
  const group = {
    '.js-btn-project-download': [download],
    '.js-btn-download-cancel': [cancel],
  }
  const state = () => ({
    classList: {
      toggle(name, hidden) {
        this[name] = hidden
      },
    },
  })
  const elements = {
    projectDownloadButton: { ...state(), dataset: {} },
    downloadProgress: state(),
    downloadProgressBar: progress,
    downloadComplete: state(),
  }
  runInNewContext(`${source}\nProject({})`, {
    AbortController,
    Blob,
    document: {
      readyState: 'loading',
      addEventListener() {},
      querySelectorAll: (selector) => group[selector] ?? [],
      getElementById: (id) => elements[id] ?? null,
    },
    fetch: (_url, { signal }) => {
      const request = Promise.withResolvers()
      requests.push({ ...request, signal })
      return request.promise
    },
    saveBlob: (blob, filename) => savedFiles.push({ blob, filename }),
  })
  return { download, cancel, requests, savedFiles, progress }
}

test('a cancelled download cannot clear the next attempt', async () => {
  const { download, cancel, requests } = openProject()
  download.click()
  cancel.click()
  assert.equal(requests[0].signal.aborted, true)

  download.click()
  requests[0].reject(new DOMException('Cancelled', 'AbortError'))
  await setImmediate()

  cancel.click()
  assert.equal(requests[1].signal.aborted, true)
})

test('a cancelled download cannot save a late response or update retry progress', async () => {
  const { download, cancel, requests, savedFiles, progress } = openProject()
  const oldBody = Promise.withResolvers()
  download.click()
  requests[0].resolve({ ok: true, headers: new Headers(), blob: () => oldBody.promise })
  await setImmediate()

  cancel.click()
  download.click()
  oldBody.resolve(new Blob(['cancelled']))
  await setImmediate()
  assert.equal(progress.style.width, '0%')
  assert.deepEqual(savedFiles, [])

  requests[1].resolve(new Response('current attempt'))
  await setImmediate()
  assert.equal(progress.style.width, '100%')
  assert.equal(savedFiles.length, 1)
  assert.equal(savedFiles[0].filename, '42.catrobat')
  assert.equal(await savedFiles[0].blob.text(), 'current attempt')
})
