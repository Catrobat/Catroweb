import { ByLineElementContainer, Translation } from './Translation'

export class TranslateComments extends Translation {
  constructor(translatedByLine, refreshLabel = undefined) {
    super(translatedByLine, refreshLabel)
    this.translationRequests = new Map()
    this._initListeners()
  }

  _initListeners() {
    this.translateCommentUrls = {}
    // The page of a single comment shows that comment outside the list of replies.
    for (const selector of ['#comments-wrapper', '#parent-comment-container']) {
      document.querySelector(selector)?.addEventListener('click', (event) => {
        const button = event.target.closest('.comment-translation-button')
        if (button) {
          event.stopPropagation()
          const commentId = button.id.substring('comment-translation-button-'.length)
          const matchingContainer = document.querySelector(
            `.comment-translation[data-translate-comment-id="translate-comment-${commentId}"]`,
          )
          const translateCommentUrl = matchingContainer.dataset.pathTranslateComment
          this.translateCommentUrls[commentId] = translateCommentUrl

          button.style.display = 'none'

          if (this.isTranslationNotAvailable(`#comment-text-translation-${commentId}`)) {
            document.getElementById(
              `comment-translation-loading-spinner-${commentId}`,
            ).style.display = 'block'
            this.loadSupportedLanguages().then(() =>
              this.translateComment(translateCommentUrl, commentId),
            )
          } else {
            this.openTranslatedComment(commentId)
          }
        }

        const removeButton = event.target.closest('.remove-comment-translation-button')
        if (removeButton) {
          event.stopPropagation()
          const commentId = removeButton.id.substring('remove-comment-translation-button-'.length)
          this.translationRequests.set(
            commentId,
            (this.translationRequests.get(commentId) ?? 0) + 1,
          )
          document.getElementById(
            `comment-translation-loading-spinner-${commentId}`,
          ).style.display = 'none'
          removeButton.style.display = 'none'
          document.getElementById(`comment-translation-button-${commentId}`).style.display = 'block'
          document.getElementById(`comment-translation-wrapper-${commentId}`).style.display = 'none'
          document.getElementById(`comment-text-wrapper-${commentId}`).style.display = 'block'
        }
      })
    }
  }

  setTranslatedCommentData(commentId, data) {
    const commentTextTranslation = document.getElementById(`comment-text-translation-${commentId}`)
    commentTextTranslation.textContent = data.translation
    commentTextTranslation.setAttribute('lang', data.target_language)

    const byLineElements = new ByLineElementContainer(
      document.getElementById(`comment-translation-before-languages-${commentId}`),
      document.getElementById(`comment-translation-between-languages-${commentId}`),
      document.getElementById(`comment-translation-after-languages-${commentId}`),
      document.getElementById(`comment-translation-first-language-${commentId}`),
      document.getElementById(`comment-translation-second-language-${commentId}`),
    )

    this.setTranslationCredit(data, byLineElements, (sourceLanguage, targetLanguage) => {
      document.getElementById(`comment-translation-loading-spinner-${commentId}`).style.display =
        'block'
      return this.translateComment(
        this.translateCommentUrls[commentId],
        commentId,
        sourceLanguage,
        targetLanguage,
      )
    })
  }

  openTranslatedComment(commentId) {
    document.getElementById(`comment-translation-loading-spinner-${commentId}`).style.display =
      'none'
    document.getElementById(`remove-comment-translation-button-${commentId}`).style.display =
      'block'
    document.getElementById(`comment-translation-wrapper-${commentId}`).style.display = 'block'
    document.getElementById(`comment-text-wrapper-${commentId}`).style.display = 'none'
  }

  commentNotTranslated(commentId, error) {
    document.getElementById(`comment-translation-loading-spinner-${commentId}`).style.display =
      'none'
    // A failed "translate again" keeps the translation that is already shown.
    if (
      document.getElementById(`remove-comment-translation-button-${commentId}`).style.display !==
      'block'
    ) {
      document.getElementById(`comment-translation-button-${commentId}`).style.display = 'block'
    }
    this.showTranslationFailed(error)
  }

  translateComment(
    translateCommentUrl,
    commentId,
    sourceLanguage = null,
    targetLanguage = this.targetLanguage,
  ) {
    const params = new URLSearchParams({ target_language: targetLanguage })
    if (sourceLanguage) params.set('source_language', sourceLanguage)
    const request = (this.translationRequests.get(commentId) ?? 0) + 1
    this.translationRequests.set(commentId, request)
    const isCurrent = () => request === this.translationRequests.get(commentId)

    return fetch(`${translateCommentUrl}?${params}`, {
      method: 'GET',
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`Translation failed: ${response.status}`, { cause: response.status })
        }
        return response.json()
      })
      .then((data) => {
        if (!isCurrent()) return
        this.setTranslatedCommentData(commentId, data)
        this.openTranslatedComment(commentId)
      })
      .catch((error) => {
        if (isCurrent()) this.commentNotTranslated(commentId, error)
      })
  }
}
