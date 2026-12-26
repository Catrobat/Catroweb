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
  }

  captchaWidget = null

  connect() {
    if (this.captchaEndpointValue) {
      initCaptchaWidget(this.captchaEndpointValue).then((widget) => {
        this.captchaWidget = widget
      })
    }
  }

  disconnect() {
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
    const data = {
      email: document.getElementById('email').value,
      captcha_token: this.captchaWidget?.getToken() ?? '',
    }
    let response
    try {
      response = await this.fetchPost(this.apiPathValue, data)
    } catch {
      showSnackbar(
        '#share-snackbar',
        'Oops, that did not work. Please try again!',
        SnackbarDuration.error,
      )
      return
    }

    if (response.status === 429) {
      showSnackbar(
        '#share-snackbar',
        'Too many password reset attempts. Please wait a while and try again.',
        SnackbarDuration.error,
      )
      return
    }

    if (response.status === 403) {
      showSnackbar(
        '#share-snackbar',
        'CAPTCHA check did not pass. Please try again!',
        SnackbarDuration.error,
      )
      return
    }

    if (response.status === 204) {
      window.location.href = this.checkYourMailsUrlValue
      return
    }

    if (response.status === 422) {
      response.text().then((text) => {
        this.handleValidationError(text)
      })
      return
    }

    response.text().then((text) => {
      console.error(`Password reset error: ${response.status}${text}`)
    })
    showSnackbar(
      '#share-snackbar',
      'Oops, that did not work. Please try again!',
      SnackbarDuration.error,
    )
  }

  handleValidationError(responseText) {
    const responseObj = JSON.parse(responseText)
    const byField = extractFieldErrors(responseObj)
    showValidationMessage(byField.email, 'email')
  }
}
