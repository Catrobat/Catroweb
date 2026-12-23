export class CustomTranslationApi {
  /**
   * @param {Promise<string[]|null>|null} definedLanguages the project's custom-translation languages, fetched once
   *   per page; lookups for other languages are skipped instead of each answering 404.
   */
  constructor(programSection, baseUrl = '', definedLanguages = null) {
    this.programSection = programSection === 'credits' ? 'credit' : programSection
    this.baseUrl = baseUrl
    this.definedLanguages = definedLanguages
  }

  async getCustomTranslation(programId, language, successCallback, errorCallback = () => {}) {
    const languages = await this.definedLanguages
    if (Array.isArray(languages) && !languages.includes(language)) {
      errorCallback(new Error('No custom translation for this language', { cause: 404 }))
      return
    }

    try {
      const response = await fetch(
        `${this.baseUrl}/api/projects/${programId}/translation/${this.programSection}/${language}`,
        {
          method: 'GET',
        },
      )

      if (!response.ok) {
        throw new Error(`Error: ${response.status}`, { cause: response.status })
      }
      const data = await response.json()
      successCallback(data.translation)
    } catch (error) {
      errorCallback(error)
    }
  }

  // The visitor's locale may include a region, whereas the editor always requests an exact code.
  async getCustomTranslationForLocale(programId, locale, successCallback) {
    const [language, region] = locale.replaceAll('_', '-').split('-')
    const base = language.toLowerCase()
    // The custom translation API currently supports only two-letter languages and country variants.
    if (!/^[a-z]{2}$/.test(base)) return

    const candidates = /^[a-zA-Z]{2}$/.test(region ?? '')
      ? [`${base}-${region.toUpperCase()}`, base]
      : [base]
    for (const candidate of candidates) {
      let unavailable = false
      await this.getCustomTranslation(programId, candidate, successCallback, (error) => {
        // Some site locales use a region that the API does not recognize (400).
        unavailable = error?.cause === 404 || error?.cause === 400
      })
      if (!unavailable) return
    }
  }

  deleteCustomTranslation(programId, language) {
    return fetch(
      `${this.baseUrl}/api/projects/${programId}/translation/${this.programSection}/${language}`,
      { method: 'DELETE' },
    )
  }

  saveCustomTranslation(programId, text, language) {
    return fetch(
      `${this.baseUrl}/api/projects/${programId}/translation/${this.programSection}/${language}`,
      {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ text }),
      },
    )
  }

  async getCustomTranslationLanguages(programId) {
    try {
      const response = await fetch(
        `${this.baseUrl}/api/projects/${programId}/translation/languages`,
        {
          method: 'GET',
        },
      )

      if (!response.ok) {
        throw new Error(`Error: ${response.status}`)
      }

      return await response.json()
    } catch (error) {
      throw new Error(`Error fetching languages: ${error.message}`, { cause: error })
    }
  }
}
