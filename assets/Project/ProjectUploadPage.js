import AcceptLanguage from '../Api/AcceptLanguage.js'
import './ProjectUpload.css'

document.addEventListener('DOMContentLoaded', () => {
  const container = document.querySelector('.project-upload')
  if (!container) return

  const apiUrl = container.dataset.apiUrl
  const flavor = container.dataset.flavor || 'pocketcode'
  const projectUrlTemplate = container.dataset.projectUrl

  const trans = {
    dropHere: container.dataset.transDropHere || 'Drag & drop your .catrobat file here',
    orBrowse: container.dataset.transOrBrowse || 'or click to browse',
    upload: container.dataset.transUpload || 'Upload',
    uploading: container.dataset.transUploading || 'Uploading...',
    uploadSuccess: container.dataset.transSuccess || 'Project uploaded successfully!',
    uploadError: container.dataset.transUploadError || 'Upload failed.',
    invalidFile: container.dataset.transInvalidFile || 'Please select a .catrobat file',
    fileTooLarge: container.dataset.transFileTooLarge || 'File is too large',
    unauthorized: container.dataset.transUnauthorized || 'You must be logged in.',
    rateLimited: container.dataset.transRateLimited || 'Too many uploads.',
    viewProject: container.dataset.transViewProject || 'View Project',
    uploadAnother: container.dataset.transUploadAnother || 'Upload Another',
  }

  const dropZone = document.getElementById('upload-drop-zone')
  const fileInput = document.getElementById('upload-file-input')
  const fileInfo = document.getElementById('upload-file-info')
  const fileName = document.getElementById('upload-file-name')
  const removeBtn = document.getElementById('upload-file-remove')
  const submitBtn = document.getElementById('upload-submit')
  const progressContainer = document.getElementById('upload-progress')
  const progressFill = document.getElementById('upload-progress-fill')
  const progressText = document.getElementById('upload-progress-text')
  const errorContainer = document.getElementById('upload-error')
  const errorMessage = document.getElementById('upload-error-text')
  const successContainer = document.getElementById('upload-success')

  // Initialize text from translations
  const dropText = dropZone.querySelector('.project-upload__drop-text')
  const browseText = dropZone.querySelector('.project-upload__browse-text')
  if (dropText) dropText.textContent = trans.dropHere
  if (browseText) browseText.textContent = trans.orBrowse
  submitBtn.textContent = trans.upload

  let selectedFile = null
  let pendingCompletionId = null
  let uploading = false

  // Drag and drop
  dropZone.addEventListener('dragover', (e) => {
    e.preventDefault()
    if (!uploading) dropZone.classList.add('drag-over')
  })

  dropZone.addEventListener('dragleave', () => {
    dropZone.classList.remove('drag-over')
  })

  dropZone.addEventListener('drop', (e) => {
    e.preventDefault()
    dropZone.classList.remove('drag-over')
    const files = e.dataTransfer.files
    if (files.length > 0) {
      handleFile(files[0])
    }
  })

  fileInput.addEventListener('change', () => {
    if (fileInput.files.length > 0) {
      handleFile(fileInput.files[0])
    }
  })

  removeBtn.addEventListener('click', () => {
    clearFile()
    hideError()
    fileInput.focus()
  })

  function clearFile() {
    discardUpload()
    selectedFile = null
    fileInput.value = ''
    fileInfo.style.display = 'none'
    submitBtn.disabled = true
    submitBtn.style.display = 'none'
  }

  function handleFile(file) {
    if (uploading) return
    if (!file.name.toLowerCase().endsWith('.catrobat')) {
      clearFile()
      showError(trans.invalidFile)
      return
    }
    discardUpload()
    selectedFile = file
    fileName.textContent = `${file.name} (${formatSize(file.size)})`
    fileInfo.style.display = 'flex'
    submitBtn.style.display = 'inline-flex'
    submitBtn.textContent = trans.upload
    successContainer.style.display = 'none'
    // Same limit the server enforces (it stays the real gate): don't offer an upload that can only be rejected.
    const maxFileSize = Number(container.dataset.maxFileSize) || Infinity
    submitBtn.disabled = file.size > maxFileSize
    if (submitBtn.disabled) {
      fileInput.value = ''
      showError(`${trans.fileTooLarge}: ${formatSize(file.size)} > ${formatSize(maxFileSize)}`)
    } else {
      hideError()
    }
  }

  submitBtn.addEventListener('click', () => {
    if (selectedFile && !uploading) {
      uploadProject(selectedFile)
    }
  })

  function formatSize(bytes) {
    if (bytes < 1024) return `${bytes} B`
    if (bytes < 1048576) return `${(bytes / 1024).toFixed(1)} KB`
    return `${(bytes / 1048576).toFixed(1)} MB`
  }

  function showError(msg) {
    errorMessage.textContent = msg
    errorContainer.style.display = 'flex'
  }

  function hideError() {
    errorContainer.style.display = 'none'
  }

  // Resumable upload (/api/projects/uploads): any size up to the server's limit, sent in chunks that each fit
  // through Cloudflare's request limit; a dropped connection only costs the current chunk.
  async function uploadProject(file) {
    uploading = true
    fileInput.disabled = true
    removeBtn.disabled = true
    hideError()
    submitBtn.disabled = true
    submitBtn.textContent = trans.uploading
    progressContainer.style.display = 'flex'
    setProgress(0)

    let uploadId = pendingCompletionId
    try {
      if (!uploadId) {
        const upload = await requestJson('POST', `${apiUrl}/uploads`, {
          file_size: file.size,
          flavor,
          private: false,
        })
        uploadId = upload.id
        for (let index = 0; index < upload.total_chunks; index++) {
          const offset = index * upload.chunk_size
          const blob = file.slice(offset, Math.min(offset + upload.chunk_size, file.size))
          const checksum = computeMd5Hex(new Uint8Array(await blob.arrayBuffer()))
          await sendChunkWithRetry(uploadId, index, blob, checksum, (loaded) =>
            setProgress((offset + loaded) / file.size),
          )
        }
        pendingCompletionId = uploadId
      }
      setProgress(1)
      const result = await completeUpload(uploadId)
      pendingCompletionId = null
      showSuccess(result)
    } catch (error) {
      const status = error?.status
      // Keep completed chunks after temporary completion failures, including rate limits.
      if (!pendingCompletionId || (status && status !== 409 && status !== 429 && status < 500)) {
        discardUpload(uploadId)
      }
      showUploadError(error)
    } finally {
      uploading = false
      fileInput.value = ''
      fileInput.disabled = false
      removeBtn.disabled = false
      progressContainer.style.display = 'none'
    }
  }

  function discardUpload(uploadId = pendingCompletionId) {
    pendingCompletionId = null
    if (uploadId) {
      // Best effort: an abandoned upload would otherwise hold its chunks for a day.
      requestJson('DELETE', `${apiUrl}/uploads/${uploadId}`).catch(() => {})
    }
  }

  function setProgress(fraction) {
    const percent = Math.round(Math.min(fraction, 1) * 100)
    progressFill.style.width = `${percent}%`
    progressText.textContent = `${percent}%`
  }

  async function requestJson(method, url, body = null, extraHeaders = {}) {
    const response = await fetch(url, {
      method,
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        // The server words its rejection reasons in this language, not in the browser's.
        'Accept-Language': new AcceptLanguage().get(),
        ...(body ? { 'Content-Type': 'application/json' } : {}),
        ...extraHeaders,
      },
      body: body ? JSON.stringify(body) : null,
    })
    let data = {}
    try {
      data = await response.json()
    } catch {
      // empty or non-JSON body
    }
    if (!response.ok) {
      throw { status: response.status, body: data }
    }
    return data
  }

  // Checking a big project runs on a background worker: completing answers 202 with a job, polled until it is done.
  // Completing is idempotent, so once the job is finished, completing again answers with its outcome (the created
  // project, or why it was rejected). A dropped connection or a 409 (an earlier call still working) is retried.
  async function completeUpload(uploadId) {
    const deadline = Date.now() + 10 * 60 * 1000
    let serverFailures = 0
    for (;;) {
      try {
        const result = await requestJson('POST', `${apiUrl}/uploads/${uploadId}/complete`, null, {
          Prefer: 'respond-async',
        })
        if (result?.type !== 'project_upload') return result
        await waitForJob(result, deadline)
      } catch (error) {
        // A server-side failure keeps the chunks: worth a couple of later attempts before giving up.
        if (error.body?.error?.type === 'upload_failed' && ++serverFailures <= 2) {
          await wait(15000)
          continue
        }
        const stillWorking =
          !error.status || [409, 502, 503, 504, 520, 522, 524].includes(error.status)
        if (!stillWorking || Date.now() > deadline) throw error
        await wait(5000)
      }
    }
  }

  async function waitForJob(job, deadline) {
    const jobUrl = `${apiUrl.replace(/\/projects\/?$/, '')}/jobs/${encodeURIComponent(job.id)}`
    while (job.state === 'queued' || job.state === 'running') {
      if (Date.now() > deadline) throw { status: 504, body: {} }
      await wait(2000)
      job = await requestJson('GET', jobUrl)
    }
    // A server-side failure (chunks kept) counts like the synchronous one; a rejection is answered by completing again.
    if (job.state === 'failed' && (job.error_status ?? 500) >= 500) {
      throw { status: job.error_status ?? 500, body: { error: { type: 'upload_failed' } } }
    }
  }

  function wait(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms))
  }

  async function sendChunkWithRetry(uploadId, index, blob, checksum, onProgress) {
    for (let attempt = 1; ; attempt++) {
      try {
        return await sendChunk(uploadId, index, blob, checksum, onProgress)
      } catch (error) {
        const retryable = error.status === 0 || error.status >= 500
        if (!retryable || attempt >= 3) throw error
        await wait(attempt * 2000)
      }
    }
  }

  function sendChunk(uploadId, index, blob, checksum, onProgress) {
    return new Promise((resolve, reject) => {
      const formData = new FormData()
      formData.append('chunk', blob, 'chunk')
      formData.append('checksum', checksum)
      const xhr = new XMLHttpRequest()
      xhr.upload.addEventListener('progress', (e) => {
        if (e.lengthComputable) onProgress(e.loaded)
      })
      xhr.addEventListener('load', () => {
        if (xhr.status === 204) {
          resolve()
          return
        }
        let body = {}
        try {
          body = JSON.parse(xhr.responseText)
        } catch {
          // empty or non-JSON body
        }
        reject({ status: xhr.status, body })
      })
      xhr.addEventListener('error', () => reject({ status: 0, body: {} }))
      xhr.open('POST', `${apiUrl}/uploads/${uploadId}/chunks/${index}`)
      xhr.withCredentials = true
      xhr.setRequestHeader('Accept', 'application/json')
      xhr.send(formData)
    })
  }

  function showSuccess(response) {
    const projectId = response.project_id || response.id || ''
    const projectUrl = projectUrlTemplate
      ? projectUrlTemplate.replace('__ID__', projectId)
      : `/app/project/${projectId}`

    const successText = document.getElementById('upload-success-text')
    const viewBtn = document.getElementById('upload-view-project')
    const anotherBtn = document.getElementById('upload-another')

    if (viewBtn) {
      viewBtn.href = projectUrl
      viewBtn.textContent = trans.viewProject
      viewBtn.style.display = projectId ? 'inline-block' : 'none'
    }
    if (anotherBtn) {
      anotherBtn.textContent = trans.uploadAnother
      anotherBtn.addEventListener(
        'click',
        () => {
          successContainer.style.display = 'none'
          fileInfo.style.display = 'none'
          submitBtn.disabled = true
          submitBtn.textContent = trans.upload
          submitBtn.style.display = 'block'
          dropZone.style.display = 'flex'
          selectedFile = null
          fileInput.value = ''
          // Re-arm the status message and keep keyboard focus from being lost with the hidden button.
          if (successText) successText.textContent = ''
          fileInput.focus()
        },
        { once: true },
      )
    }

    successContainer.style.display = 'block'
    dropZone.style.display = 'none'
    fileInfo.style.display = 'none'
    submitBtn.style.display = 'none'
    // Fill the status region once it is rendered, so screen readers announce the change.
    if (successText) successText.textContent = trans.uploadSuccess
  }

  function showUploadError(error) {
    const status = error?.status
    // API errors look like {"error": {"type": "...", "message": "..."}}
    const details = error?.body?.error || {}
    let message = trans.uploadError
    if (status === 401) {
      message = trans.unauthorized
    } else if (status === 429) {
      message = trans.rateLimited
    } else if (details.type === 'upload_failed') {
      message = trans.uploadError
    } else if (details.type === 'file_too_large') {
      message = `${trans.fileTooLarge}: ${details.message || ''}`.trim()
    } else if (typeof details.message === 'string' && details.message !== '') {
      message = details.message
    }
    showError(message)
    // Retrying the same too-large file can only fail again; picking another file re-enables the button.
    submitBtn.disabled = details.type === 'file_too_large'
    submitBtn.textContent = trans.upload
  }

  // Minimal MD5 implementation (RFC 1321)
  // Based on Joseph Myers' implementation, compacted for file checksums
  function computeMd5Hex(uint8Array) {
    function md5cycle(x, k) {
      let a = x[0],
        b = x[1],
        c = x[2],
        d = x[3]
      a = ff(a, b, c, d, k[0], 7, -680876936)
      d = ff(d, a, b, c, k[1], 12, -389564586)
      c = ff(c, d, a, b, k[2], 17, 606105819)
      b = ff(b, c, d, a, k[3], 22, -1044525330)
      a = ff(a, b, c, d, k[4], 7, -176418897)
      d = ff(d, a, b, c, k[5], 12, 1200080426)
      c = ff(c, d, a, b, k[6], 17, -1473231341)
      b = ff(b, c, d, a, k[7], 22, -45705983)
      a = ff(a, b, c, d, k[8], 7, 1770035416)
      d = ff(d, a, b, c, k[9], 12, -1958414417)
      c = ff(c, d, a, b, k[10], 17, -42063)
      b = ff(b, c, d, a, k[11], 22, -1990404162)
      a = ff(a, b, c, d, k[12], 7, 1804603682)
      d = ff(d, a, b, c, k[13], 12, -40341101)
      c = ff(c, d, a, b, k[14], 17, -1502002290)
      b = ff(b, c, d, a, k[15], 22, 1236535329)
      a = gg(a, b, c, d, k[1], 5, -165796510)
      d = gg(d, a, b, c, k[6], 9, -1069501632)
      c = gg(c, d, a, b, k[11], 14, 643717713)
      b = gg(b, c, d, a, k[0], 20, -373897302)
      a = gg(a, b, c, d, k[5], 5, -701558691)
      d = gg(d, a, b, c, k[10], 9, 38016083)
      c = gg(c, d, a, b, k[15], 14, -660478335)
      b = gg(b, c, d, a, k[4], 20, -405537848)
      a = gg(a, b, c, d, k[9], 5, 568446438)
      d = gg(d, a, b, c, k[14], 9, -1019803690)
      c = gg(c, d, a, b, k[3], 14, -187363961)
      b = gg(b, c, d, a, k[8], 20, 1163531501)
      a = gg(a, b, c, d, k[13], 5, -1444681467)
      d = gg(d, a, b, c, k[2], 9, -51403784)
      c = gg(c, d, a, b, k[7], 14, 1735328473)
      b = gg(b, c, d, a, k[12], 20, -1926607734)
      a = hh(a, b, c, d, k[5], 4, -378558)
      d = hh(d, a, b, c, k[8], 11, -2022574463)
      c = hh(c, d, a, b, k[11], 16, 1839030562)
      b = hh(b, c, d, a, k[14], 23, -35309556)
      a = hh(a, b, c, d, k[1], 4, -1530992060)
      d = hh(d, a, b, c, k[4], 11, 1272893353)
      c = hh(c, d, a, b, k[7], 16, -155497632)
      b = hh(b, c, d, a, k[10], 23, -1094730640)
      a = hh(a, b, c, d, k[13], 4, 681279174)
      d = hh(d, a, b, c, k[0], 11, -358537222)
      c = hh(c, d, a, b, k[3], 16, -722521979)
      b = hh(b, c, d, a, k[6], 23, 76029189)
      a = hh(a, b, c, d, k[9], 4, -640364487)
      d = hh(d, a, b, c, k[12], 11, -421815835)
      c = hh(c, d, a, b, k[15], 16, 530742520)
      b = hh(b, c, d, a, k[2], 23, -995338651)
      a = ii(a, b, c, d, k[0], 6, -198630844)
      d = ii(d, a, b, c, k[7], 10, 1126891415)
      c = ii(c, d, a, b, k[14], 15, -1416354905)
      b = ii(b, c, d, a, k[5], 21, -57434055)
      a = ii(a, b, c, d, k[12], 6, 1700485571)
      d = ii(d, a, b, c, k[3], 10, -1894986606)
      c = ii(c, d, a, b, k[10], 15, -1051523)
      b = ii(b, c, d, a, k[1], 21, -2054922799)
      a = ii(a, b, c, d, k[8], 6, 1873313359)
      d = ii(d, a, b, c, k[15], 10, -30611744)
      c = ii(c, d, a, b, k[6], 15, -1560198380)
      b = ii(b, c, d, a, k[13], 21, 1309151649)
      a = ii(a, b, c, d, k[4], 6, -145523070)
      d = ii(d, a, b, c, k[11], 10, -1120210379)
      c = ii(c, d, a, b, k[2], 15, 718787259)
      b = ii(b, c, d, a, k[9], 21, -343485551)
      x[0] = add32(a, x[0])
      x[1] = add32(b, x[1])
      x[2] = add32(c, x[2])
      x[3] = add32(d, x[3])
    }
    function cmn(q, a, b, x, s, t) {
      a = add32(add32(a, q), add32(x, t))
      return add32((a << s) | (a >>> (32 - s)), b)
    }
    function ff(a, b, c, d, x, s, t) {
      return cmn((b & c) | (~b & d), a, b, x, s, t)
    }
    function gg(a, b, c, d, x, s, t) {
      return cmn((b & d) | (c & ~d), a, b, x, s, t)
    }
    function hh(a, b, c, d, x, s, t) {
      return cmn(b ^ c ^ d, a, b, x, s, t)
    }
    function ii(a, b, c, d, x, s, t) {
      return cmn(c ^ (b | ~d), a, b, x, s, t)
    }
    function add32(a, b) {
      return (a + b) & 0xffffffff
    }
    function rhex(n) {
      const hex = '0123456789abcdef'
      let s = ''
      for (let j = 0; j < 4; j++)
        s += hex.charAt((n >> (j * 8 + 4)) & 0x0f) + hex.charAt((n >> (j * 8)) & 0x0f)
      return s
    }

    const n = uint8Array.length
    const state = [1732584193, -271733879, -1732584194, 271733878]
    let i
    for (i = 64; i <= n; i += 64) {
      const k = new Array(16)
      for (let j = 0; j < 64; j += 4)
        k[j >> 2] =
          uint8Array[i - 64 + j] |
          (uint8Array[i - 64 + j + 1] << 8) |
          (uint8Array[i - 64 + j + 2] << 16) |
          (uint8Array[i - 64 + j + 3] << 24)
      md5cycle(state, k)
    }
    const tail = new Array(16).fill(0)
    for (let j = 0; j < n - i + 64; j++) tail[j >> 2] |= uint8Array[i - 64 + j] << ((j % 4) << 3)
    tail[(n - i + 64) >> 2] |= 0x80 << (((n % 64) % 4) << 3)
    if (n % 64 > 55) {
      md5cycle(state, tail)
      tail.fill(0)
    }
    tail[14] = (n * 8) & 0xffffffff
    tail[15] = Math.floor((n * 8) / 4294967296)
    md5cycle(state, tail)

    return rhex(state[0]) + rhex(state[1]) + rhex(state[2]) + rhex(state[3])
  }
})
