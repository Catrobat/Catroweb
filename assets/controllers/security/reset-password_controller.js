import { extractFieldErrors } from '../../Api/ResponseHelper'
import { AjaxController } from '../../Components/AjaxController'
import { showValidationMessage } from '../../Components/TextField'
import { SnackbarDuration, showSnackbar } from '../../Layout/Snackbar'
import { initCaptchaWidget } from '../../Security/CaptchaWidget'

/* stimulusFetch: 'lazy' */
export default class extends AjaxController {
  static values = {
    apiPath: String,
    checkYourMailsUrl: String,
    captchaEndpoint: String,
    rateLimitedMessage: String,
    captchaFailedMessage: String,
    errorMessage: String,
  }

  captchaWidget = null
  captchaInitialization = null

  connect() {
    if (this.captchaEndpointValue) {
      const initialization = initCaptchaWidget(this.captchaEndpointValue)
      this.captchaInitialization = initialization
      initialization.then((widget) => {
        if (this.captchaInitialization !== initialization) {
          widget.destroy()
          return
        }
        this.captchaWidget = widget
      })
    }
  }

  disconnect() {
    this.captchaInitialization = null
    this.captchaWidget?.destroy()
    this.captchaWidget = null
  }

  /**
   * Request email to reset password
   *
   * data-action="click->security--reset_password#requestPasswordResetEmail"
   *
   * @returns {Promise<void>}
   */
  async requestPasswordResetEmail() {
    if (this.requestPending) return
    this.requestPending = true
    try {
      await this.sendPasswordResetEmail()
    } finally {
      this.requestPending = false
    }
  }

  async sendPasswordResetEmail() {
    const data = {
      email: document.getElementById('email').value,
      captcha_token: this.captchaWidget?.getToken() ?? '',
    }
    let response
    try {
      response = await this.fetchPost(this.apiPathValue, data)
    } catch {
      showValidationMessage('', 'email')
      showSnackbar('#share-snackbar', this.errorMessageValue, SnackbarDuration.error)
      // The server may have used up the CAPTCHA token before the connection dropped
      this.captchaWidget?.reset()
      return
    }

    // A CAPTCHA token works only once. Invalid input (422) is rejected before the server uses it.
    if (![204, 422].includes(response.status)) {
      this.captchaWidget?.reset()
    }

    if (response.status === 429) {
      showValidationMessage('', 'email')
      showSnackbar('#share-snackbar', this.rateLimitedMessageValue, SnackbarDuration.error)
      return
    }

    if (response.status === 403) {
      showValidationMessage('', 'email')
      showSnackbar('#share-snackbar', this.captchaFailedMessageValue, SnackbarDuration.error)
      return
    }

    if (response.status === 204) {
      window.location.href = this.checkYourMailsUrlValue
      return
    }

    if (response.status === 422) {
      const text = await response.text().catch(() => '')
      this.handleValidationError(text)
      return
    }

    response.text().then((text) => {
      console.error(`Password reset error: ${response.status}${text}`)
    })
    showValidationMessage('', 'email')
    showSnackbar('#share-snackbar', this.errorMessageValue, SnackbarDuration.error)
  }

  handleValidationError(responseText) {
    try {
      const responseObj = JSON.parse(responseText)
      const byField = extractFieldErrors(responseObj)
      if (byField?.email) {
        showValidationMessage(byField.email, 'email')
        return
      }
    } catch {
      // Fall through to generic error snackbar on invalid JSON
    }
    showValidationMessage('', 'email')
    showSnackbar('#share-snackbar', this.errorMessageValue, SnackbarDuration.error)
  }
}
