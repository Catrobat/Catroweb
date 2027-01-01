/* global globalConfiguration */

/**
 * The text for a 403 response: the account state that caused it (see AccountStateEventListener.php),
 * or the fallback when the account is fine and only the permission is missing.
 */
export async function accountState403Message(response, translations, fallbackMsg) {
  // A missing permission is often answered without a body
  const body = await response.json().catch(() => null)
  switch (body?.error?.message) {
    case 'Please complete your registration.':
      return globalConfiguration.messages.completeRegistrationText
    case 'Email verification required.':
      return (
        translations.unverified ||
        globalConfiguration.messages.accountNotVerifiedText ||
        'Please make sure you are logged in and your account\u2019s email is verified.'
      )
    case 'Parental consent is required for users under 14.':
      return globalConfiguration.messages.parentalConsentText
    case 'Your account has been suspended.':
      return (
        translations.suspended ||
        globalConfiguration.messages.accountSuspendedText ||
        'Your account has been suspended due to community reports.'
      )
    default:
      return fallbackMsg || translations.error || 'Oops, something did not work. Please try again!'
  }
}

/**
 * Handles 403 responses that indicate account-state issues (unverified email, suspended account).
 * Parses the JSON body and shows an appropriate SweetAlert2 dialog.
 *
 * @param {Response} response  - The fetch Response with status 403
 * @param {object} translations - Translation keys: { unverified, suspended, error }
 * @param {string} fallbackMsg  - Default message when 403 is not an account-state error
 */
export async function handleAccountState403(response, translations, fallbackMsg) {
  const [{ default: Swal }, text] = await Promise.all([
    import('sweetalert2'),
    accountState403Message(response, translations, fallbackMsg),
  ])
  Swal.fire({
    text,
    icon: 'warning',
    customClass: { confirmButton: 'btn btn-primary' },
    buttonsStyling: false,
  })
}
