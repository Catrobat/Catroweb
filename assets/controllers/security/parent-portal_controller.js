import { AjaxController } from '../../Components/AjaxController'
import { showValidationMessage } from '../../Components/TextField'
import { SnackbarDuration, showSnackbar } from '../../Layout/Snackbar'
import { initCaptchaWidget } from '../../Security/CaptchaWidget'

/* stimulusFetch: 'lazy' */
export default class extends AjaxController {
  static values = {
    sendLinkPath: String,
    captchaEndpoint: String,
    emailRequiredMessage: String,
    sendingMessage: String,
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

  async requestManagementLink() {
    const emailInput = document.getElementById('parent-email')
    const email = emailInput?.value?.trim() || ''

    if (!email) {
      showValidationMessage(this.emailRequiredMessageValue, 'parent-email')
      return
    }

    showValidationMessage('', 'parent-email')

    const submitBtn = document.getElementById('parent-portal-submit')
    const submitLabel = submitBtn?.textContent
    if (submitBtn) {
      submitBtn.disabled = true
      submitBtn.textContent = this.sendingMessageValue
    }

    const data = {
      email,
      captcha_token: this.captchaWidget?.getToken() ?? '',
    }

    try {
      const response = await this.fetchPost(this.sendLinkPathValue, data)

      // A CAPTCHA token works only once. Invalid input (422) is rejected before the server uses it.
      if (![200, 204, 422].includes(response.status)) {
        this.captchaWidget?.reset()
      }

      if (response.status === 429) {
        showSnackbar('#share-snackbar', this.rateLimitedMessageValue, SnackbarDuration.error)
        return
      }

      if (response.status === 403) {
        showSnackbar('#share-snackbar', this.captchaFailedMessageValue, SnackbarDuration.error)
        return
      }

      if (response.status === 204 || response.status === 200) {
        document.getElementById('parent-portal-form')?.classList.add('d-none')
        document.getElementById('parent-portal-success')?.classList.remove('d-none')
        return
      }

      if (response.status === 422) {
        const obj = await response.json().catch(() => null)
        if (obj?.email) {
          showValidationMessage(obj.email, 'parent-email')
          return
        }
      }

      showSnackbar('#share-snackbar', this.errorMessageValue, SnackbarDuration.error)
    } catch {
      showSnackbar('#share-snackbar', this.errorMessageValue, SnackbarDuration.error)
      // The server may have used up the CAPTCHA token before the connection dropped
      this.captchaWidget?.reset()
    } finally {
      if (submitBtn) {
        submitBtn.disabled = false
        submitBtn.textContent = submitLabel
      }
    }
  }
}
