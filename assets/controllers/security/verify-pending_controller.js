import { Controller } from '@hotwired/stimulus'
import AcceptLanguage from '../../Api/AcceptLanguage'
import { extractFieldErrors } from '../../Api/ResponseHelper'
import { handleAccountState403 } from '../../Security/AccountStateErrorHandler'

/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static targets = ['form', 'email', 'password', 'submit', 'feedback']
  static values = {
    apiPath: String,
    changedText: String,
    rateLimitedText: String,
    errorText: String,
  }

  // The address the account has now (the prefilled value); the API treats a new spelling of it as no change.
  currentEmail = ''

  connect() {
    this.currentEmail = this.emailTarget.value.trim()
  }

  /**
   * Corrects the email address of an account that is not verified yet. The API sends the verification mail to the
   * new address; accounts with a password must confirm it, like on the profile page.
   *
   * data-action="submit->security--verify-pending#change"
   */
  async change(event) {
    event.preventDefault()
    if (!this.formTarget.reportValidity()) {
      return
    }

    const email = this.emailTarget.value.trim()
    if (email.toLowerCase() === this.currentEmail.toLowerCase()) {
      // Nothing to change, so no mail is sent: don't claim one was.
      this.showFeedback('')
      this.emailTarget.focus()
      return
    }

    const data = { email }
    if (this.hasPasswordTarget) {
      data.current_password = this.passwordTarget.value
    }

    this.submitTarget.disabled = true
    this.showFeedback('')
    try {
      const response = await fetch(this.apiPathValue, {
        method: 'PATCH',
        credentials: 'same-origin',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'Accept-Language': new AcceptLanguage().get(),
        },
        body: JSON.stringify(data),
      })
      await this.handleResponse(response, email)
    } catch {
      this.showFeedback(this.errorTextValue, 'danger')
    } finally {
      this.submitTarget.disabled = false
    }
  }

  async handleResponse(response, submittedEmail) {
    if (response.status === 204) {
      if (this.hasPasswordTarget) {
        this.passwordTarget.value = ''
      }
      this.currentEmail = submittedEmail
      this.showFeedback(this.changedTextValue, 'success')
    } else if (response.status === 422) {
      const body = await response.json().catch(() => null)
      const messages = Object.values(extractFieldErrors(body) ?? {}).filter(
        (message) => typeof message === 'string',
      )
      this.showFeedback(messages.length > 0 ? messages.join(' ') : this.errorTextValue, 'danger')
    } else if (response.status === 429) {
      this.showFeedback(this.rateLimitedTextValue, 'danger')
    } else if (response.status === 403) {
      await handleAccountState403(response, { error: this.errorTextValue }, this.errorTextValue)
    } else {
      this.showFeedback(this.errorTextValue, 'danger')
    }
  }

  showFeedback(text, type) {
    this.feedbackTarget.textContent = text
    this.feedbackTarget.className = text ? `alert alert-${type} mt-3 mb-0` : 'd-none'
  }
}
