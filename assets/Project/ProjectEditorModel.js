import AcceptLanguage from '../Api/AcceptLanguage'
import { CustomTranslationApi } from '../Api/CustomTranslationApi'
import { extractFieldErrors } from '../Api/ResponseHelper'
import { SnackbarDuration, showSnackbar } from '../Layout/Snackbar'
import { handleAccountState403 } from '../Security/AccountStateErrorHandler'

export const DIALOG = {
  CLOSE_EDITOR: 'close_editor',
  CONFIRM_DELETE: 'confirm_delete',
}

export function ProjectEditorModel(programId, textFieldModels, preloadedLanguages) {
  this.programId = programId
  this.textFieldModels = textFieldModels

  // The languages offered for a new translation: all of them minus the already defined ones.
  this.languages = {}
  this.definedLanguages = {}
  this.selectedLanguage = ''
  let allLanguages = null

  this.routing = document.getElementById('js-api-routing')
  this.baseUrl = this.routing.dataset.baseUrl
  // The index path already holds the base URL and the theme.
  this.loginUrl = `${this.routing.dataset.index}login`

  this.customTranslationApi = new CustomTranslationApi('', this.baseUrl)

  this.setOnLanguageList = (onLanguageList) => {
    this.onLanguageList = onLanguageList
  }

  this.setOnDialog = (onDialog) => {
    this.onDialog = onDialog
  }

  this.setOnButtonEnabled = (onButtonEnabled) => {
    this.onButtonEnabled = onButtonEnabled
  }

  this.setOnLanguageSelected = (onLanguageSelected) => {
    this.onLanguageSelected = onLanguageSelected
  }

  this.setOnClose = (onClose) => {
    this.onClose = onClose
  }

  this.setOnReload = (onReload) => {
    this.onReload = onReload
  }

  this.setOnTranslationsChanged = (onTranslationsChanged) => {
    this.onTranslationsChanged = onTranslationsChanged
  }

  this.setOnMachineTranslationFailed = (onMachineTranslationFailed) => {
    this.onMachineTranslationFailed = onMachineTranslationFailed
  }

  this.translationPollDelay = 3000
  // Picking a language, typing, closing or reopening the editor, or starting another prefill cancels a running one.
  this.prefillRequest = 0
  let editorSession = 0
  let editorOpen = false
  let reloadAfterClose = false
  let pendingWrites = 0

  const reloadClosedEditor = () => {
    if (reloadAfterClose && !editorOpen && pendingWrites === 0) {
      reloadAfterClose = false
      this.onReload()
    }
  }

  const trackWrite = (write) => {
    pendingWrites++
    return write.finally(() => {
      pendingWrites--
      reloadClosedEditor()
    })
  }

  const invalidateSession = () => {
    editorSession++
    this.prefillRequest++
  }

  const close = () => {
    invalidateSession()
    editorOpen = false
    this.onClose()
    reloadClosedEditor()
  }

  // Starting point for a custom translation: the owner edits it and saves as usual.
  this.prefillWithMachineTranslation = () => {
    const language = this.selectedLanguage
    if (language === '' || language === 'default') return

    const params = new URLSearchParams({ target_language: language })
    const url = `${this.baseUrl}/api/projects/${this.programId}/translation?${params}`
    const request = ++this.prefillRequest
    const isCurrent = () => request === this.prefillRequest
    // 202: the server translates in the background (about 1 s per 30 characters); ask again until it is done.
    const deadline = Date.now() + 120_000
    const poll = () =>
      fetch(url).then((response) => {
        if (response.status === 202 && Date.now() < deadline && isCurrent()) {
          return new Promise((resolve) => setTimeout(resolve, this.translationPollDelay)).then(
            () => (isCurrent() ? poll() : null),
          )
        }
        if (!response.ok || response.status === 202) {
          throw new Error(`Translation failed: ${response.status}`)
        }
        return response.json()
      })

    return poll()
      .then((data) => {
        if (!isCurrent()) return
        const translations = {
          name: data.translated_title,
          description: data.translated_description,
          credits: data.translated_credit,
        }
        for (const textField of this.textFieldModels) {
          const text = translations[textField.programSection]
          if (textField.enabled && text) textField.fillText(text)
        }
        this.onButtonEnabled(!this.areChangesSaved())
      })
      .catch(() => {
        if (isCurrent()) this.onMachineTranslationFailed?.()
      })
  }

  this.setLanguage = (language) => {
    if (language !== this.selectedLanguage) {
      invalidateSession()
      // Nothing is saved in a newly picked language, even if a partial save reached the previous one.
      for (const textField of this.textFieldModels) {
        if (textField.enabled) textField.lastSavedText = ''
      }
    }
    this.selectedLanguage = language
  }

  this.onInput = () => {
    this.prefillRequest++
    this.onButtonEnabled(!this.areChangesSaved())
  }

  this.show = (language) => {
    invalidateSession()
    editorOpen = true
    if (language === null) {
      this.selectedLanguage = Object.keys(this.languages)[0]
      this.onLanguageSelected(0)
    } else {
      this.selectedLanguage = language
    }
    this.fetchText()
  }

  this.popStateHandler = () => {
    if (this.areChangesSaved()) {
      close()
    } else {
      this.onDialog(DIALOG.CLOSE_EDITOR)
    }
  }

  this.closeEditorResult = (result) => {
    if (result.isConfirmed) {
      this.save()
    } else if (result.isDenied) {
      close()
    }
  }

  // A translation spans several requests. Report every failed field, including network failures.
  const writeTranslation = async (writeField) => {
    const session = editorSession
    const isCurrent = () => session === editorSession
    const results = await Promise.allSettled(
      this.textFieldModels.map((field) => writeField(field, isCurrent)),
    )
    // Closing the editor refreshes the translation list. A late successful write needs another
    // refresh if the editor is still closed, including when other fields in the batch failed.
    const refreshClosedTranslations = () => {
      if (
        !editorOpen &&
        results.some((result) => result.status === 'fulfilled' && result.value?.ok)
      ) {
        this.onTranslationsChanged?.()
      }
    }
    if (!isCurrent()) {
      refreshClosedTranslations()
      return
    }
    let failed = false
    for (const [index, result] of results.entries()) {
      const field = this.textFieldModels[index]
      // An unchanged or disabled field has no request.
      if (result.status === 'rejected' || result.value?.ok === false) {
        const message = await writeErrorMessage(result.value)
        if (!isCurrent()) {
          refreshClosedTranslations()
          return
        }
        field.setError(message)
        failed = true
      } else {
        field.clearError()
      }
    }
    if (failed) {
      this.onButtonEnabled?.(!this.areChangesSaved())
    } else {
      close()
    }
  }

  const writeErrorMessage = async (response) => {
    const fallback = document.getElementById('edit-text-ui').dataset.transError
    if (response?.status !== 403) return fallback
    const body = await response.json().catch(() => null)
    const page = document.querySelector('.js-project')?.dataset ?? {}
    if (body?.error?.message === 'Email verification required.') {
      return page.transAccountNotVerified || fallback
    }
    if (body?.error?.message === 'Your account has been suspended.') {
      return page.transAccountSuspended || fallback
    }
    return fallback
  }

  this.deleteTranslationResult = (result) => {
    if (result.isDenied) {
      return trackWrite(
        writeTranslation((field, isCurrent) => field.delete(this.selectedLanguage, isCurrent)),
      )
    }
  }

  this.save = () => {
    if (this.selectedLanguage === '' || this.selectedLanguage === 'default') {
      // Update default project name, credits & description
      const requestData = this.textFieldModels
        .map((textField) => textField.collectChanges(this.selectedLanguage))
        .filter((update) => update !== null)
        .reduce((acc, curr) => Object.assign(acc, curr), {})

      if (Object.keys(requestData).length === 0) {
        return
      }

      const session = editorSession
      const write = fetch(`${this.baseUrl}/api/projects/${this.programId}`, {
        method: 'PATCH',
        credentials: 'same-origin',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'Accept-Language': new AcceptLanguage().get(),
        },
        body: JSON.stringify(requestData),
      })
        .then((response) => {
          if (response.status === 401) {
            window.location.href = this.loginUrl
          } else if (response.status === 403) {
            const page = document.querySelector('.js-project')?.dataset ?? {}
            return handleAccountState403(response, {
              unverified: page.transAccountNotVerified,
              suspended: page.transAccountSuspended,
              error: document.getElementById('edit-text-ui').dataset.transError,
            })
          } else if (response.ok) {
            if (session === editorSession) {
              reloadAfterClose = false
              this.onReload()
            } else {
              reloadAfterClose = true
            }
          } else if (session === editorSession && response.status === 422) {
            return response.json().then((json) => {
              if (session !== editorSession) return
              const errors = extractFieldErrors(json)
              for (const textField of this.textFieldModels) {
                textField.setError(errors[textField.programSection] ?? '')
              }
            })
          } else if (!response.ok) {
            showSnackbar(
              '#share-snackbar',
              document.getElementById('edit-text-ui')?.dataset.transError,
              SnackbarDuration.error,
            )
          }
        })
        .catch((reason) => {
          console.error(`Unexpected error on updating project: ${reason}`)
          showSnackbar(
            '#share-snackbar',
            document.getElementById('edit-text-ui')?.dataset.transError,
            SnackbarDuration.error,
          )
        })
      return trackWrite(write)
    } else {
      return trackWrite(
        writeTranslation((field, isCurrent) =>
          field.handleTranslations(this.selectedLanguage, isCurrent),
        ),
      )
    }
  }

  this.deleteTranslation = () => {
    if (this.selectedLanguage !== '' && this.selectedLanguage !== 'default') {
      this.onDialog(DIALOG.CONFIRM_DELETE)
    }
  }

  // region private
  this.getLanguages = () => {
    const languagesPromise = preloadedLanguages
      ? preloadedLanguages
      : fetch(this.routing ? this.routing.dataset.languages : '/languages', {
          headers: { 'Accept-Language': new AcceptLanguage().get() },
        }).then((r) => r.json())
    const definedLanguagesPromise = this.customTranslationApi.getCustomTranslationLanguages(
      this.programId,
    )

    Promise.all([languagesPromise, definedLanguagesPromise])
      .then((results) => {
        allLanguages = results[0]
        this.definedLanguages = results[1]
        this.filterLanguages()
        this.onLanguageList(this.languages)
      })
      .catch((error) => console.error('Error fetching languages:', error))
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => this.getLanguages())
  } else {
    this.getLanguages()
  }

  this.filterLanguages = () => {
    const specialLanguages = ['zh-CN', 'zh-TW', 'pt-BR', 'pt-PT']

    this.languages = Object.fromEntries(
      Object.entries(allLanguages).filter(
        ([language]) =>
          !this.definedLanguages.includes(language) &&
          (language.length === 2 || specialLanguages.includes(language)),
      ),
    )
  }

  // Translations are added and deleted without a page load, so the offered languages have to follow.
  this.setDefinedLanguages = (definedLanguages) => {
    this.definedLanguages = definedLanguages
    // Still loading: getLanguages() filters once it is done.
    if (allLanguages === null) return

    const offered = Object.keys(this.languages).join()
    this.filterLanguages()
    // Rebuilding the options resets the selection, so only do it when they changed.
    if (Object.keys(this.languages).join() !== offered) this.onLanguageList(this.languages)
  }

  this.areChangesSaved = () => {
    return this.textFieldModels.every((textField) => textField.areChangesSaved())
  }

  this.fetchText = () => {
    for (const textField of this.textFieldModels) {
      textField.fetchText(this.selectedLanguage)
    }

    this.onButtonEnabled(false)
  }
  // end region
}
