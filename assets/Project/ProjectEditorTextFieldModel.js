import { CustomTranslationApi } from '../Api/CustomTranslationApi'

export function ProjectEditorTextFieldModel(
  projectId,
  sectionKey,
  hasDefaultLanguage,
  initialText,
) {
  this.text = ''
  this.lastSavedText = ''
  this.error = ''
  this.enabled = true

  this.programId = projectId
  this.programSection = sectionKey
  this.hasDefaultLanguage = hasDefaultLanguage
  this.initialText = initialText

  const tfBaseUrl = document.getElementById('js-api-routing')?.dataset?.baseUrl || ''
  this.customTranslationApi = new CustomTranslationApi(sectionKey, tfBaseUrl)
  let readRequest = 0

  this.setOnTextChanged = (onTextChanged) => {
    this.onTextChanged = onTextChanged
  }

  this.setOnError = (onError) => {
    this.onError = onError
  }

  this.setOnEnabled = (onEnabled) => {
    this.onEnabled = onEnabled
  }

  this.setOnLoading = (onLoading) => {
    this.onLoading = onLoading
  }

  this.collectChanges = () => {
    if (this.areChangesSaved() || !this.enabled) {
      return null
    }

    return { [this.programSection]: this.text }
  }

  this.handleTranslations = async (language, isCurrent) => {
    if (this.areChangesSaved() || !this.enabled) {
      return null
    }
    const text = this.text
    const response =
      text === ''
        ? await this.delete(language, isCurrent)
        : await this.customTranslationApi.saveCustomTranslation(this.programId, text, language)
    // A retry only needs to submit the fields that failed or changed since this request.
    if (response.ok && isCurrent()) this.lastSavedText = text
    return response
  }

  // The draft stays, so a later Save can restore a field whose delete went through.
  this.delete = async (language, isCurrent) => {
    const response = await this.customTranslationApi.deleteCustomTranslation(
      this.programId,
      language,
    )
    if (response.ok && isCurrent()) this.lastSavedText = ''
    return response
  }

  this.setText = (text) => {
    this.text = text
  }

  // Replaces the text as if typed, so it counts as an unsaved change.
  this.fillText = (text) => {
    this.setText(text)
    this.onTextChanged(text)
  }

  this.fetchText = (language) => {
    const request = ++readRequest
    this.clearError()

    if (language === 'default' || this.shouldDisable(language)) {
      this.setLoading(false)
      this.setEnabled(language === 'default')
      this.setText(this.initialText)
      this.onTextChanged(this.initialText)
      this.lastSavedText = this.initialText
    } else {
      this.setEnabled(false)
      this.onTextChanged('')
      this.setLoading(true)

      const getCustomTranslationSuccess = (data) => {
        if (request !== readRequest) return
        this.setLoading(false)
        this.setText(data)
        this.onTextChanged(data)
        this.lastSavedText = data
        this.setEnabled(true)
      }

      const getCustomTranslationError = () => {
        if (request !== readRequest) return
        this.setLoading(false)
        this.setText('')
        this.onTextChanged('')
        this.lastSavedText = ''
        this.setEnabled(true)
      }

      this.customTranslationApi.getCustomTranslation(
        this.programId,
        language,
        getCustomTranslationSuccess,
        getCustomTranslationError,
      )
    }
  }

  this.areChangesSaved = () => {
    return this.text === this.lastSavedText
  }

  // region private
  this.setError = (error) => {
    this.error = error
    this.onError(error)
  }

  this.clearError = () => {
    this.setError('')
  }

  this.setEnabled = (enabled) => {
    this.enabled = enabled
    this.onEnabled(enabled)
  }

  this.setLoading = (loading) => {
    this.loading = loading
    this.onLoading(loading)
  }

  this.shouldDisable = (languageSelected) => {
    // User should not be able to define custom translation if field is not defined in default language
    return !this.hasDefaultLanguage && languageSelected !== '' && languageSelected !== 'default'
  }
}
