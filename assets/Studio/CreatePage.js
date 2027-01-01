import { extractFieldErrors } from '../Api/ResponseHelper'
import '../Components/Switch'
import AcceptLanguage from '../Api/AcceptLanguage'
import { showValidationMessage } from '../Components/TextField'
import { SnackbarDuration, showSnackbar } from '../Layout/Snackbar'
import { handleAccountState403 } from '../Security/AccountStateErrorHandler'
import { compressImageIfNeeded, exceedsMaxSize, isAllowedCoverType } from './ImageCompressor'

import './CreateStudio.css'

document.addEventListener('DOMContentLoaded', () => {
  const saveButton = document.getElementById('top-app-bar__btn-save')
  const createForm = document.getElementById('studio-create-form')
  const compressedNotice = document.getElementById('studio-file-compressed')

  // Holds the (possibly compressed) file ready for upload
  let processedFile = null
  let selectionVersion = 0
  let processing = false

  saveButton.addEventListener('click', (event) => {
    if (processing) {
      event.preventDefault()
      return
    }
    if (createForm.reportValidity()) {
      event.preventDefault()
      submitForm(
        {
          url: `${document.getElementById('js-api-routing').dataset.baseUrl}/api/studios`,
        },
        {
          name: createForm.querySelector('#studio-name').value,
          description: createForm.querySelector('#studio-description').value,
          is_public: createForm.querySelector('[name="is-public"]').value,
          enable_comments: createForm.querySelector('[name="enable-comments"]').value,
          image_file: processedFile,
        },
      )
    }
  })

  function isSwitchSelected(value) {
    // Switch.html.twig renders "1"/"" initially; Switch.js writes "true"/"false" on change.
    return value === 'true' || value === '1'
  }

  async function submitForm(config, input) {
    const formData = new FormData()
    formData.append('name', input.name)
    formData.append('description', input.description)
    formData.append('is_public', isSwitchSelected(input.is_public))
    formData.append('enable_comments', isSwitchSelected(input.enable_comments))
    if (input.image_file) {
      formData.append('image_file', input.image_file)
    }

    saveButton.disabled = true
    let response
    try {
      response = await fetch(config.url, {
        method: 'POST',
        credentials: 'same-origin',
        body: formData,
        headers: {
          Accept: 'application/json',
          'Accept-Language': new AcceptLanguage().get(),
        },
      })
    } catch (error) {
      console.error('Studio creation failed:', error)
      showSnackbar(
        '#share-snackbar',
        createForm.dataset.transError || 'Oops, something did not work. Please try again!',
        SnackbarDuration.error,
      )
      return
    } finally {
      saveButton.disabled = false
    }

    if (response.status === 201) {
      window.location.href = response.headers.get('Location')
      return
    }

    if (response.status === 403) {
      await handleAccountState403(
        response,
        {
          unverified: createForm.dataset.transAccountNotVerified,
          suspended: createForm.dataset.transAccountSuspended,
        },
        createForm.dataset.transError,
      )
      return
    }

    if (response.status === 429) {
      showValidationMessage(
        createForm.dataset.transRateLimited ||
          "You're performing studio actions too quickly. Please wait a moment.",
        'studio-name',
      )
      return
    }

    if (response.status === 422) {
      try {
        handleValidationError(await response.text())
        return
      } catch {
        // A disconnected response body or invalid JSON needs the same feedback as a failed request.
      }
    }

    showSnackbar(
      '#share-snackbar',
      createForm.dataset.transError || 'Oops, something did not work. Please try again!',
      SnackbarDuration.error,
    )
  }

  function handleValidationError(responseText) {
    const responseObj = JSON.parse(responseText)
    const byField = extractFieldErrors(responseObj)
    showValidationMessage(byField.name, 'studio-name')
    showValidationMessage(byField.description, 'studio-description')
    if (byField.image_file) {
      fileName.textContent = byField.image_file
      fileName.classList.add('error-text')
    } else {
      fileName.textContent = currentFileName
      fileName.classList.remove('error-text')
    }
  }

  const fileInput = document.getElementById('studio-file-input')
  const uploadCoverButton = document.getElementById('studio-upload-cover-button')
  const fileName = document.getElementById('studio-file-name')
  const previewImage = document.getElementById('studio-preview-image')
  const deleteButton = document.getElementById('studio-delete-button')
  const emptyFileMsg = fileName.textContent
  let currentFileName = emptyFileMsg

  if (uploadCoverButton) {
    uploadCoverButton.addEventListener('click', (event) => {
      if (event.target !== fileInput) {
        fileInput.click()
      }
    })
  }

  fileInput.addEventListener('change', async (event) => {
    const version = ++selectionVersion
    processing = false
    processedFile = null
    previewImage.style.display = 'none'
    deleteButton.style.display = 'none'
    const file = event.target.files[0]
    compressedNotice.style.display = 'none'

    if (!file) {
      resetFileInput()
      return
    }

    if (!isAllowedCoverType(file)) {
      fileName.textContent =
        createForm.dataset.transInvalidType || 'Invalid image type. Please use JPEG, PNG, or GIF.'
      fileName.classList.add('error-text')
      processedFile = null
      return
    }

    currentFileName = file.name.length > 20 ? `${file.name.substring(0, 17)}...` : file.name
    fileName.textContent = currentFileName
    fileName.classList.remove('error-text')

    if (exceedsMaxSize(file)) {
      fileName.textContent = createForm.dataset.transCompressing || 'Compressing image...'
    }

    processing = true
    try {
      const result = await compressImageIfNeeded(file)
      if (version !== selectionVersion) return
      processedFile = result.file

      if (result.wasCompressed) {
        compressedNotice.style.display = 'block'
        currentFileName =
          processedFile.name.length > 20
            ? `${processedFile.name.substring(0, 17)}...`
            : processedFile.name
        fileName.textContent = currentFileName
      }

      // A GIF is never compressed, so it can still be too large here.
      if (exceedsMaxSize(result.file)) {
        fileName.textContent =
          createForm.dataset.transFileTooLarge ||
          'Image is too large even after compression. Please choose a smaller file.'
        fileName.classList.add('error-text')
        processedFile = null
        return
      }

      // Display image preview
      const reader = new FileReader()
      reader.onload = (e) => {
        if (version !== selectionVersion) return
        previewImage.src = e.target.result
        previewImage.style.display = 'block'
        deleteButton.style.display = 'flex'
      }
      reader.readAsDataURL(processedFile)
    } catch {
      if (version !== selectionVersion) return
      fileName.textContent = createForm.dataset.transCompressionFailed || 'Failed to process image.'
      fileName.classList.add('error-text')
      processedFile = null
    } finally {
      if (version === selectionVersion) processing = false
    }
  })

  deleteButton.addEventListener('click', () => {
    resetFileInput()
  })

  function resetFileInput() {
    selectionVersion++
    processing = false
    fileInput.value = ''
    processedFile = null
    currentFileName = emptyFileMsg
    fileName.textContent = currentFileName
    fileName.classList.remove('error-text')
    compressedNotice.style.display = 'none'
    previewImage.style.display = 'none'
    deleteButton.style.display = 'none'
  }
})
