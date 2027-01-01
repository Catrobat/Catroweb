import AcceptLanguage from '../Api/AcceptLanguage'
import { CustomTranslationApi } from '../Api/CustomTranslationApi'
import { escapeAttr } from '../Components/HtmlEscape'
import { showCustomTopBarTitle, showDefaultTopBarTitle } from '../Layout/TopBar'

export function ProjectEditorNavigation(projectDescriptionCredits, programId, programEditor) {
  const self = this

  this.programId = programId
  this.programEditor = programEditor

  this.body = document.body
  this.editTextNavigation = document.getElementById('edit-text-navigation')
  this.navigationLanguageList = document.getElementById('navigation-language-list')

  this.languages = {}

  const navBaseUrl = document.getElementById('js-api-routing')?.dataset?.baseUrl || ''
  this.customTranslationApi = new CustomTranslationApi('', navBaseUrl)
  let translationsRequest = 0

  this.translationsText = projectDescriptionCredits.dataset.transTranslations
  this.defaultText = projectDescriptionCredits.dataset.transDefault
  this.translationTitleText = projectDescriptionCredits.dataset.transTranslationTitle
  this.editDefaultText = projectDescriptionCredits.dataset.transEditDefault
  this.editTranslationText = projectDescriptionCredits.dataset.transEditTranslation
  this.createTranslationText = projectDescriptionCredits.dataset.transCreateTranslation

  let openerId

  document.getElementById('add-translation-button').addEventListener('click', () => {
    openerId = 'add-translation-button'
    this.openEditor(null, true, false, this.createTranslationText)
  })

  this.renderDefaultButtonHtml = () => `
    <li>
      <button type="button" id="edit-default-button" class="text-icon-aligned edit-defined-translation" data-value="default" aria-label="${escapeAttr(this.editDefaultText)}">
        <span class="language-code"></span>
        <span class="language-name">${this.defaultText}</span>
        <span data-bs-toggle="tooltip" title="${escapeAttr(this.editDefaultText)}" class="catro-icon-button material-icons trailing-icon" style="font-size: 1.75rem;" aria-hidden="true">edit</span>
      </button>
    </li>
  `

  // Render default button immediately so it's available before async fetches complete
  this.navigationLanguageList.innerHTML = this.renderDefaultButtonHtml()

  // Load languages and translations asynchronously
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', getLanguages)
  } else {
    getLanguages()
  }

  document.addEventListener('click', (event) => {
    const translationButton = event.target.closest('.edit-defined-translation')
    if (translationButton) {
      openerId = translationButton.id
      const language = translationButton.dataset.value
      const languageName = translationButton.dataset.language

      if (language === 'default') {
        self.openEditor(language, false, false, self.editDefaultText)
      } else {
        self.openEditor(
          language,
          false,
          true,
          self.translationTitleText.replace('%language%', languageName),
        )
      }
    }
  })

  // A row that is gone after a redraw (deleted language) falls back to the Default row
  const focusRow = (id) => {
    const row = document.getElementById(id) || document.getElementById('edit-default-button')
    row.focus()
  }

  this.show = () => {
    window.history.pushState(
      { type: 'ProjectEditorNavigation', id: programId, full: true },
      document.title,
      '#navigation',
    )

    window.addEventListener('popstate', this.popStateHandler)
    showCustomTopBarTitle(this.translationsText, () => {
      window.history.back()
    })

    this.body.classList.add('overflow-hidden')
    this.editTextNavigation.classList.remove('d-none')
    focusRow('edit-default-button')
  }

  this.popStateHandler = () => {
    this.close()
  }

  this.close = () => {
    window.removeEventListener('popstate', this.popStateHandler)
    showDefaultTopBarTitle()

    this.body.classList.remove('overflow-hidden')
    this.editTextNavigation.classList.add('d-none')
    document.getElementById('edit-project-button').focus()
  }

  this.openEditor = (language, showLanguageSelect, showDeleteButton, headerText) => {
    window.removeEventListener('popstate', this.popStateHandler)
    // The rows take focus, so they must not stay reachable behind the editor
    this.editTextNavigation.inert = true

    this.programEditor.show(
      this.reopenNavigation,
      language,
      showLanguageSelect,
      showDeleteButton,
      headerText,
    )
  }

  this.reopenNavigation = () => {
    window.addEventListener('popstate', this.popStateHandler)

    showCustomTopBarTitle(this.translationsText, () => {
      window.history.back()
    })

    this.editTextNavigation.classList.remove('d-none')
    // An inert list cannot take focus
    this.editTextNavigation.inert = false
    focusRow(openerId)

    this.getTranslations()
  }

  function getLanguages() {
    const routing = document.getElementById('js-api-routing')
    const languagesUrl = routing ? routing.dataset.languages : '/languages'
    fetch(languagesUrl, { headers: { 'Accept-Language': new AcceptLanguage().get() } })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`HTTP ${response.status}`)
        }
        return response.json()
      })
      .then((data) => {
        self.languages = data
      })
      .catch((error) => {
        console.error('Error fetching languages:', error)
      })
      .finally(() => {
        self.getTranslations()
      })
  }

  this.setOnTranslationsLoaded = (onTranslationsLoaded) => {
    this.onTranslationsLoaded = onTranslationsLoaded
  }

  this.getTranslations = () => {
    const request = ++translationsRequest
    return this.customTranslationApi
      .getCustomTranslationLanguages(this.programId)
      .then((languages) => {
        if (request !== translationsRequest) return
        this.showTranslations(languages)
        this.onTranslationsLoaded?.(languages)
      })
      .catch((error) => {
        console.error('Error fetching translations:', error)
      })
  }

  this.showTranslations = (translationLanguages) => {
    const focusedId = this.navigationLanguageList.contains(document.activeElement)
      ? document.activeElement.id
      : null
    let html = this.renderDefaultButtonHtml()

    translationLanguages.forEach((language) => {
      const langName = this.languages[language] || language
      const editLabel = escapeAttr(this.editTranslationText.replace('%language%', langName))
      html += `
        <li>
          <button type="button" id="edit-${escapeAttr(language)}-button" class="text-icon-aligned edit-defined-translation" data-value="${escapeAttr(language)}" data-language="${escapeAttr(langName)}" aria-label="${editLabel}">
            <span class="language-code">${escapeAttr(language)}</span>
            <span class="language-name">${escapeAttr(langName)}</span>
            <span data-bs-toggle="tooltip" title="${editLabel}" class="catro-icon-button material-icons trailing-icon" style="font-size: 1.75rem;" aria-hidden="true">edit</span>
          </button>
        </li>
      `
    })

    this.navigationLanguageList.innerHTML = html
    if (focusedId !== null) focusRow(focusedId)
  }
}
