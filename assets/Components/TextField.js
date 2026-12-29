import '@material/web/iconbutton/icon-button.js'
import '@material/web/textfield/filled-text-field.js'

// The <input> of a Material text field sits in its shadow root, where it belongs to no form, so the browser never
// submits on Enter. Click the submit button of the form (or role="form" block) instead, as it would for a plain input.
// Only a button that says type="submit" counts: forms that are saved from a top bar stay as they are.
document.addEventListener('keydown', (event) => {
  // isComposing: that Enter only confirms the text of an input method (e.g. Japanese)
  if (event.key !== 'Enter' || event.repeat || event.isComposing) return

  const field = event.target.closest('md-filled-text-field')
  // Not from a button inside the field (password visibility), and not from a multi-line field
  if (!field || field !== event.target || field.type === 'textarea') return

  const submit = field.closest('form, [role="form"]')?.querySelector('button[type="submit"]')
  if (!submit) return

  event.preventDefault()
  submit.click()
})

export function showValidationMessage(msg, textFieldId) {
  const element = document.getElementById(textFieldId)
  if (!element) return

  if (element.matches('md-filled-text-field')) {
    element.error = Boolean(msg)
    element.errorText = msg || ''
    return
  }

  if (element instanceof HTMLInputElement) {
    const errorElement = document.getElementById(`${textFieldId}-error`)

    element.setAttribute('aria-invalid', String(Boolean(msg)))

    if (errorElement) {
      errorElement.textContent = msg || ''
      errorElement.hidden = !msg
    }
  }
}
