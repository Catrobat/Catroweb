import { escapeAttr } from '../Components/HtmlEscape'
import { handleAccountState403 } from '../Security/AccountStateErrorHandler'

import '@material/web/textfield/outlined-text-field.js'

export async function showAppealDialog({ apiUrl, translations }) {
  const { default: Swal } = await import('sweetalert2')
  const placeholder = translations.placeholder || 'Explain why this content should not be hidden...'

  Swal.fire({
    title: translations.title || 'Appeal this decision',
    html: `
      <md-outlined-text-field id="appeal-reason"
                              style="display: block; width: 100%;"
                              type="textarea"
                              rows="5"
                              maxlength="5000"
                              placeholder="${escapeAttr(placeholder)}"></md-outlined-text-field>
    `,
    focusConfirm: false,
    showCancelButton: true,
    allowOutsideClick: false,
    customClass: {
      confirmButton: 'btn btn-primary',
      cancelButton: 'btn btn-outline-primary',
    },
    buttonsStyling: false,
    confirmButtonText: translations.submit || 'Submit Appeal',
    cancelButtonText: translations.cancel || 'Cancel',
    preConfirm: () => {
      const reason = document.getElementById('appeal-reason')?.value?.trim()
      if (!reason) {
        Swal.showValidationMessage('Please provide a reason for your appeal')
        return false
      }
      return submitAppeal(Swal, apiUrl, reason, translations)
    },
  })
}

function submitAppeal(Swal, apiUrl, reason, translations) {
  return fetch(apiUrl, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ reason }),
  })
    .then((response) => {
      if (response.status === 201) {
        Swal.fire({
          text: translations.success || 'Your appeal has been submitted for review.',
          icon: 'success',
          customClass: { confirmButton: 'btn btn-primary' },
          buttonsStyling: false,
        })
        return true
      } else if (response.status === 409) {
        Swal.showValidationMessage(
          translations.alreadyPending || 'You already have a pending appeal.',
        )
        return false
      } else if (response.status === 403) {
        return handleAccountState403(response, translations).then(() => false)
      } else if (response.status === 429) {
        Swal.showValidationMessage(
          translations.rateLimited ||
            "You're submitting appeals too quickly. Please wait and try again.",
        )
        return false
      } else if (response.status === 400 || response.status === 422) {
        return response
          .json()
          .then((body) => {
            const serverMessage = body?.error?.details?.[0]?.message || body?.error?.message
            Swal.showValidationMessage(
              serverMessage || translations.error || 'Oops, that did not work. Please try again!',
            )
            return false
          })
          .catch(() => {
            Swal.showValidationMessage(
              translations.error || 'Oops, that did not work. Please try again!',
            )
            return false
          })
      } else {
        Swal.showValidationMessage(
          translations.error || 'Oops, that did not work. Please try again!',
        )
        return false
      }
    })
    .catch(() => {
      Swal.showValidationMessage(translations.error || 'Oops, that did not work. Please try again!')
      return false
    })
}
