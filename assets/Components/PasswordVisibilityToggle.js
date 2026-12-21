export class PasswordVisibilityToggle {
  constructor(selector = '.password-toggle') {
    for (const element of document.querySelectorAll(selector)) {
      new SinglePasswordVisibilityToggle(element).initListeners()
    }
  }
}

class SinglePasswordVisibilityToggle {
  constructor(ref) {
    this.toggleButton = ref
  }

  initListeners() {
    const passwordField = this.getPasswordField()
    if (passwordField) {
      this.updatePressedState(passwordField)
    }

    this.toggleButton.addEventListener('click', (event) => {
      event.preventDefault()
      this.toggleVisibility()
    })
  }

  getPasswordField() {
    return this.toggleButton.dataset.passwordField
      ? document.getElementById(this.toggleButton.dataset.passwordField)
      : this.toggleButton.parentElement.querySelector('input')
  }

  updatePressedState(passwordField) {
    const visible = passwordField.type === 'text'
    if (this.toggleButton.matches('md-icon-button')) {
      // Material renders aria-pressed on its internal button through these properties.
      this.toggleButton.toggle = true
      this.toggleButton.selected = visible
    } else {
      this.toggleButton.setAttribute('aria-pressed', String(visible))
    }
  }

  toggleVisibility() {
    const passwordField = this.getPasswordField()
    if (!passwordField) return

    const icon = this.toggleButton.querySelector('.material-icons') || this.toggleButton
    if (passwordField.type === 'text') {
      passwordField.type = 'password'
      icon.textContent = 'visibility'
    } else if (passwordField.type === 'password') {
      passwordField.type = 'text'
      icon.textContent = 'visibility_off'
    }
    this.updatePressedState(passwordField)
  }
}
