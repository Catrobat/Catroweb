import { extractFieldErrors } from '../../Api/ResponseHelper'
import { AjaxController } from '../../Components/AjaxController'
import { showValidationMessage } from '../../Components/TextField'
import { SnackbarDuration, showSnackbar } from '../../Layout/Snackbar'
import { ageFromDateOfBirth } from '../../Security/Age.js'
import { initCaptchaWidget } from '../../Security/CaptchaWidget'
import { LoginTokenHandler } from '../../Security/LoginTokenHandler'

/* stimulusFetch: 'lazy' */
export default class extends AjaxController {
  static values = {
    baseUrl: String,
    apiPath: String,
    captchaEndpoint: String,
    rateLimitedMessage: String,
    captchaFailedMessage: String,
    errorMessage: String,
  }

  captchaWidget = null
  captchaInitialization = null
  cleanupBirthDateListeners = null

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

    const dobInput = document.getElementById('date-of-birth')
    const parentSection = document.getElementById('parent-email-section')
    if (dobInput && parentSection) {
      const updateParentSection = () => {
        const dob = dobInput.value
        parentSection.style.display = dob && ageFromDateOfBirth(dob) < 14 ? '' : 'none'
      }
      const handleChange = () => {
        dobInput.setAttribute('aria-invalid', 'false')

        const errorElement = document.getElementById('date-of-birth-error')
        if (errorElement) {
          errorElement.textContent = ''
          errorElement.hidden = true
        }
        updateParentSection()
      }
      dobInput.addEventListener('change', handleChange)
      window.addEventListener('pageshow', updateParentSection)
      this.cleanupBirthDateListeners = () => {
        dobInput.removeEventListener('change', handleChange)
        window.removeEventListener('pageshow', updateParentSection)
      }
      updateParentSection()
    }
  }

  disconnect() {
    this.captchaInitialization = null
    this.cleanupBirthDateListeners?.()
    this.cleanupBirthDateListeners = null
    this.captchaWidget?.destroy()
    this.captchaWidget = null
  }

  /**
   * Handle user registration
   *
   * data-action="submit->security--registration#register"
   *
   * @returns {Promise<void>}
   */
  async register(event) {
    event?.preventDefault()
    this.initRegistrationButton()
    this.spinRegistrationButton()

    const data = {
      username: document.getElementById('username').value.trim(),
      email: document.getElementById('email').value,
      password: document.getElementById('password').value,
      captcha_token: this.captchaWidget?.getToken() ?? '',
      date_of_birth: document.getElementById('date-of-birth').value,
      parent_email: document.getElementById('parent-email').value || undefined,
    }

    let response
    try {
      response = await this.fetchPost(this.apiPathValue, data)
    } catch (error) {
      console.error('Registration request failed:', error)
      showSnackbar('#share-snackbar', this.errorMessageValue, SnackbarDuration.error)
      // The server may have used up the CAPTCHA token before the connection dropped
      this.captchaWidget?.reset()
      return
    } finally {
      this.resetRegistrationButton()
    }

    // A CAPTCHA token works only once. Invalid input (422) is rejected before the server uses it.
    if (![201, 422].includes(response.status)) {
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

    if (response.status === 201) {
      const loginTokenHandler = new LoginTokenHandler()
      loginTokenHandler.login(data)
      return
    }

    if (response.status === 422) {
      this.handleValidationError(await response.text().catch(() => ''))
      return
    }

    response.text().then((text) => {
      console.error(`Registration error: ${response.status}${text}`)
    })
    showSnackbar('#share-snackbar', this.errorMessageValue, SnackbarDuration.error)
  }

  registrationButton = null
  registrationButtonSpinner = null

  initRegistrationButton() {
    if (null === this.registrationButton) {
      this.registrationButton = document.getElementById('register-btn')
    }
    if (null === this.registrationButtonSpinner) {
      this.registrationButtonSpinner = document.getElementById('register-btn__spinner')
    }
  }

  spinRegistrationButton() {
    this.registrationButton.disabled = true
    this.registrationButtonSpinner.classList.remove('d-none')
  }

  resetRegistrationButton() {
    this.registrationButton.disabled = false
    this.registrationButtonSpinner.classList.add('d-none')
  }

  handleValidationError(responseText) {
    try {
      const responseObj = JSON.parse(responseText)
      const byField = extractFieldErrors(responseObj)
      showValidationMessage(byField.username, 'username')
      showValidationMessage(byField.email, 'email')
      showValidationMessage(byField.password, 'password')
      showValidationMessage(byField.date_of_birth, 'date-of-birth')
      showValidationMessage(byField.parent_email, 'parent-email')
    } catch (error) {
      console.error('Invalid registration validation response:', error)
      showSnackbar('#share-snackbar', this.errorMessageValue, SnackbarDuration.error)
    }
  }
}
