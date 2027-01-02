/* global globalConfiguration */
/* global myProfileConfiguration */

import { saveBlob } from '../Components/SaveBlob.js'
import 'external-svg-loader'
import '../Components/FullscreenListModal'
import '../Components/TextField'
import '../Components/TabBar'
import { Modal } from 'bootstrap'
import { ApiDeleteFetch, ApiFetch, ApiPatchFetch } from '../Api/ApiHelper'
import { escapeHtml } from '../Components/HtmlEscape'
import { prepareImageFileForUpload, readFileAsDataUrl } from '../Components/ImageUploadHelper'
import MessageDialogs from '../Components/MessageDialogs'
import { PasswordVisibilityToggle } from '../Components/PasswordVisibilityToggle'
import { withDisabledButton } from '../Components/PendingButton'
import { updatePictureSources } from '../Layout/ImageVariants'
import { SnackbarDuration, showSnackbar } from '../Layout/Snackbar'
import { ProjectList } from '../Project/ProjectList'
import { handleAccountState403 } from '../Security/AccountStateErrorHandler'
import { achievementBadgeHtml } from './AchievementBadge'
import { usernameToSave } from './ProfileUsername'
import VerifyAccountHandler from './VerifyAccountHandler'

import './Profile.css'
import './Achievements.css'
import '../Project/ProjectsBrowse.css'

document.addEventListener('DOMContentLoaded', () => {
  if (window.location.search.includes('profileChangeSuccess')) {
    window.history.replaceState(
      undefined,
      document.title,
      window.location.origin + window.location.pathname,
    )
  }

  new PasswordVisibilityToggle()

  const ownProjects = document.getElementById('own-projects')
  const baseUrl = ownProjects.dataset.baseUrl
  new OwnProfile(baseUrl).initializeAll()
  new VerifyAccountHandler().init()
  initProfileAchievements()
  initProjectList(ownProjects, 'user-projects', '/api/projects/user')
  initLikedProjects()

  // Appeal button for suspended accounts
  const appealBtn = document.getElementById('btn-appeal-user')
  if (appealBtn) {
    import('../Moderation/AppealDialog').then(({ showAppealDialog }) => {
      appealBtn.addEventListener('click', () => {
        showAppealDialog({
          contentType: appealBtn.dataset.contentType,
          contentId: appealBtn.dataset.contentId,
          apiUrl: appealBtn.dataset.appealUrl,
          translations: {
            title: appealBtn.dataset.transAppealTitle,
            placeholder: appealBtn.dataset.transAppealPlaceholder,
            reasonRequired: appealBtn.dataset.transAppealReasonRequired,
            submit: appealBtn.dataset.transAppealSubmit,
            cancel: appealBtn.dataset.transAppealCancel,
            success: appealBtn.dataset.transAppealSuccess,
            alreadyPending: appealBtn.dataset.transAppealAlreadyPending,
            error: appealBtn.dataset.transAppealError,
            rateLimited: appealBtn.dataset.transAppealRateLimited,
          },
        })
      })
    })
  }
})

// Says why the API refused a change. The account texts are on the studios section of the page.
function showRefusal(response) {
  const texts = document.querySelector('.js-profile-studios')?.dataset
  return handleAccountState403(
    response,
    { unverified: texts?.transAccountNotVerified, suspended: texts?.transAccountSuspended },
    myProfileConfiguration.messages.unspecifiedErrorText,
  )
}

class OwnProfile {
  constructor(baseUrl) {
    this.baseUrl = baseUrl
    // One upload at a time: a slow one could otherwise replace the picture chosen after it.
    this.isUploadingPicture = false
  }

  initializeAll() {
    this.initProfilePictureChange()
    this.initSaveProfileSettings()
    this.initSaveSecuritySettings()
    this.initExportData()
    this.initDeleteAccount()
  }

  updateProfilePicture(pictureDataUrl) {
    return window.fetch(`${this.baseUrl}/api/users/me`, {
      method: 'PATCH',
      credentials: 'same-origin',
      headers: { 'Content-type': 'application/json' },
      body: JSON.stringify({ picture: pictureDataUrl }),
    })
  }

  updateProfile(data, successCallback, finalCallback) {
    new ApiPatchFetch(
      `${this.baseUrl}/api/users/me`,
      data,
      'Save Profile',
      myProfileConfiguration.messages.unspecifiedErrorText,
      successCallback,
      { 403: showRefusal },
      finalCallback,
    ).run()
  }

  initProfilePictureChange() {
    const avatarElements = document.getElementsByClassName('profile__basic-info__avatar')
    if (avatarElements.length) {
      this.avatarElement = avatarElements[0]
      this.avatarElement.addEventListener('click', () => {
        if (this.isUploadingPicture) return

        const input = document.createElement('input')
        input.type = 'file'
        input.accept = 'image/*'
        input.style.display = 'none'
        input.addEventListener('cancel', () => input.remove(), { once: true })
        document.body.appendChild(input)
        this.addProfilePictureChangeListenerToInput(input)
        input.click()
      })

      if (globalConfiguration.environment === 'test') {
        const input = document.createElement('input')
        input.type = 'file'
        input.accept = 'image/*'
        this.addProfilePictureChangeListenerToInput(input)
        input.name = 'own-profile-picture-upload-field'
        input.className = 'd-none'
        this.avatarElement.appendChild(input)
      }
    }
  }

  addProfilePictureChangeListenerToInput(input) {
    input.addEventListener('change', async () => {
      input.remove()
      if (this.isUploadingPicture) return

      this.isUploadingPicture = true
      let loadingSpinner
      if (this.avatarElement) {
        const loadingSpinnerTemplate = document.getElementById(
          'profile-loading-spinner-template',
        ).content
        this.avatarElement.appendChild(loadingSpinnerTemplate.cloneNode(true))
        loadingSpinner = this.avatarElement.getElementsByClassName(
          loadingSpinnerTemplate.children[0].className,
        )[0]
      }

      const removeLoadingSpinner = () => {
        if (
          loadingSpinner &&
          this.avatarElement &&
          loadingSpinner.parentElement === this.avatarElement
        ) {
          this.avatarElement.removeChild(loadingSpinner)
          loadingSpinner = null
        }
      }

      const processed = await prepareImageFileForUpload(input.files?.[0])
      if (!processed.ok) {
        this.isUploadingPicture = false
        removeLoadingSpinner()
        showSnackbar(
          '#share-snackbar',
          myProfileConfiguration.messages.profilePictureInvalid,
          SnackbarDuration.error,
        )
        return
      }

      try {
        const image = await readFileAsDataUrl(processed.file)
        const response = await this.updateProfilePicture(image)
        if (response.status === 403) {
          await showRefusal(response)
          return
        }
        if (response.status !== 204) {
          showSnackbar(
            '#share-snackbar',
            myProfileConfiguration.messages.profilePictureInvalid,
            SnackbarDuration.error,
          )
          return
        }

        const avatarImage = this.avatarElement?.querySelector('.profile__basic-info__avatar__img')
        if (avatarImage) {
          updatePictureSources(avatarImage, null, 'thumb', image)
        }
        showSnackbar('#share-snackbar', myProfileConfiguration.messages.imageUploadSuccess)
      } catch {
        showSnackbar(
          '#share-snackbar',
          myProfileConfiguration.messages.profilePictureInvalid,
          SnackbarDuration.error,
        )
      } finally {
        this.isUploadingPicture = false
        removeLoadingSpinner()
      }
    })
  }

  initSaveProfileSettings() {
    const initialUsername = document.getElementById('profile-username')?.getAttribute('value') ?? ''
    const emailField = document.getElementById('profile-email')
    const initialEmail = emailField.getAttribute('value') ?? ''
    // Same rule as the API: a new spelling of the same address is no change
    const emailChanged = () => emailField.value.toLowerCase() !== initialEmail.toLowerCase()
    // Not rendered for accounts that sign in only with OAuth: they have no password to confirm with
    const passwordField = document.getElementById('profile-email-current-password')
    const syncPasswordField = () => {
      if (passwordField) {
        document
          .getElementById('profile-email-current-password-wrapper')
          .classList.toggle('d-none', !emailChanged())
        passwordField.required = emailChanged()
      }
    }
    emailField.addEventListener('input', syncPasswordField)

    const saveButton = document.getElementById('profile_settings-save_action')
    saveButton.addEventListener('click', () => {
      // Also when the value changed without an input event (autofill, restored form state)
      syncPasswordField()
      const form = document.getElementById('profile-settings-form')
      if (form.reportValidity() === true) {
        const formData = new window.FormData(form)
        const data = {}
        formData.forEach((value, key) => {
          data[key] = value
        })
        const username = usernameToSave(data.username, initialUsername)
        if (username === undefined) {
          delete data.username
        } else {
          data.username = username
        }
        if (!emailChanged()) {
          delete data.current_password
        }
        withDisabledButton(
          saveButton,
          () =>
            new Promise((resolve) => {
              this.updateProfile(
                data,
                () => {
                  window.location.search = 'profileChangeSuccess'
                },
                resolve,
              )
            }),
        )
      }
    })
  }

  initSaveSecuritySettings() {
    const saveButton = document.getElementById('security_settings-save_action')
    saveButton.addEventListener('click', () => {
      const form = document.getElementById('security-settings-form')
      if (form.reportValidity() === true) {
        const formData = new window.FormData(form)
        if (formData.get('password') !== formData.get('repeat-password')) {
          MessageDialogs.showErrorMessage(
            myProfileConfiguration.messages.security.passwordsDontMatch,
          )
        } else {
          const data = {
            current_password: formData.get('current-password'),
            password: formData.get('password'),
          }
          withDisabledButton(
            saveButton,
            () =>
              new Promise((resolve) => {
                let closed
                const onSuccess = () => {
                  closed = MessageDialogs.showSuccessMessage(
                    myProfileConfiguration.messages.passwordChangedSuccessText,
                  ).then(() => {
                    form.reset()
                    Modal.getInstance(document.getElementById('security-settings-modal')).hide()
                  })
                }
                this.updateProfile(data, onSuccess, () => resolve(closed))
              }),
          )
        }
      }
    })
  }

  initExportData() {
    const btn = document.getElementById('btn-export-data')
    if (!btn) return

    const originalHTML = btn.innerHTML
    const loadingText = btn.dataset.transExportLoading
    const errorText = btn.dataset.transExportError
    const rateLimitedText = btn.dataset.transExportRateLimited

    btn.addEventListener('click', async () => {
      btn.disabled = true
      btn.innerHTML = `<span class="spinner-border spinner-border-sm me-1" role="status"></span> ${loadingText}`

      try {
        const response = await new ApiFetch(
          `${this.baseUrl}/api/users/me/data-export`,
          'GET',
          undefined,
          'none',
        ).generateAuthenticatedFetch()

        if (response.ok) {
          const data = await response.json()
          const blob = new Blob([JSON.stringify(data, null, 2)], {
            type: 'application/json',
          })
          saveBlob(blob, 'my-data-export.json')
        } else if (response.status === 401) {
          window.location.href = `${this.baseUrl}/app/login`
          return
        } else if (response.status === 429) {
          MessageDialogs.showErrorMessage(rateLimitedText)
        } else {
          MessageDialogs.showErrorMessage(errorText)
        }
      } catch {
        MessageDialogs.showErrorMessage(errorText)
      } finally {
        btn.innerHTML = originalHTML
        btn.disabled = false
      }
    })
  }

  initDeleteAccount() {
    const routingDataset = document.getElementById('js-api-routing').dataset
    const deleteBtn = document.getElementById('btn-delete-account')
    deleteBtn?.addEventListener('click', async () => {
      let dialogClosed = false
      let dismissed = false
      const restoreFocus = () => {
        if (dialogClosed && dismissed && !deleteBtn.disabled && deleteBtn.isConnected) {
          deleteBtn.focus()
        }
      }

      await withDisabledButton(deleteBtn, async () => {
        const msgParts =
          myProfileConfiguration.userSettings.deleteAccount.confirmationText.split('\n')
        const { default: Swal } = await import('sweetalert2')
        const firePromise = Swal.fire({
          title: msgParts[0],
          html: `${msgParts[1]}<br><br>${msgParts[2]}`,
          icon: 'warning',
          showCancelButton: true,
          allowOutsideClick: false,
          returnFocus: false,
          didClose: () => {
            dialogClosed = true
            restoreFocus()
          },
          customClass: {
            confirmButton: 'btn btn-danger',
            cancelButton: 'btn btn-outline-primary',
          },
          buttonsStyling: false,
          confirmButtonText: msgParts[3],
          cancelButtonText: msgParts[4],
        })
        document.querySelector('.swal2-container.swal2-backdrop-show').style.backgroundColor =
          'rgba(220, 53, 69, 0.75)' // changes the color of the overlay
        const result = await firePromise
        dismissed = result.isDismissed
        if (result.value) {
          await new Promise((resolve) => {
            new ApiDeleteFetch(
              `${this.baseUrl}/api/users/me`,
              'Delete User',
              myProfileConfiguration.messages.unspecifiedErrorText,
              () => {
                window.location.href = routingDataset.index
              },
              { 403: showRefusal },
              resolve,
            ).run()
          })
        }
      })

      // The close callback and the button guard can finish in either order.
      restoreFocus()
    })
  }
}

function initProfileAchievements() {
  const container = document.querySelector('.js-profile-achievements')
  if (!container) {
    return
  }

  const baseUrl = container.dataset.baseUrl
  const userId = container.dataset.userId
  const title = container.dataset.transTitle

  fetch(`${baseUrl}/api/users/${userId}/achievements`, {
    headers: { Accept: 'application/json' },
  })
    .then((r) => {
      if (!r.ok) throw new Error(`HTTP ${r.status}`)
      return r.json()
    })
    .then((response) => {
      const achievements = Array.isArray(response) ? response : response?.data || []
      if (!achievements || achievements.length === 0) {
        container.remove()
        return
      }

      const badgesHtml = achievements
        .map(
          (achievement) =>
            '<div class="achievement__badge achievement__badge--profile">' +
            achievementBadgeHtml(achievement, 'profile') +
            '</div>',
        )
        .join('')

      container.innerHTML =
        '<hr>' +
        '<h3>' +
        escapeHtml(title) +
        '</h3>' +
        '<div class="horizontal-scrolling-wrapper">' +
        badgesHtml +
        '</div>' +
        '<hr>'
    })
    .catch((error) => {
      console.error('Failed to load profile achievements:', error)
      container.remove()
    })
}

// Loaded when the tab is opened for the first time: most visits to the profile don't need this list.
function initLikedProjects() {
  const tab = document.getElementById('liked-projects-tab')
  const tabBar = tab.closest('md-tabs')
  const load = () => {
    if (tabBar.activeTab !== tab) return
    tabBar.removeEventListener('change', load)
    initProjectList(
      document.getElementById('liked-projects'),
      'liked',
      '/api/projects?category=liked',
    )
  }
  tabBar.addEventListener('change', load)
}

function initProjectList(container, category, path) {
  const { baseUrl, theme, property, emptyMessage } = container.dataset

  new ProjectList(
    container,
    category,
    `${baseUrl}${path}`,
    property,
    theme,
    30,
    emptyMessage,
    {},
  ).loadMoreOnPageScroll()
}
