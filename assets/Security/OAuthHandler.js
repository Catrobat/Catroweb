export class OAuthHandler {
  constructor() {
    const oAuthGreeting = document.querySelector('.js-oauth-greeting')
    if (!oAuthGreeting) {
      this.show = undefined
      return
    }
    this.show = oAuthGreeting.dataset.isFirstOauthLogin
    this.infoText = oAuthGreeting.dataset.transInfo
    this.infoTitle = oAuthGreeting.dataset.transTitle
    this.infoConfirm = oAuthGreeting.dataset.transOk
  }

  async showOAuthFirstLoginInformationIfNecessary() {
    let alreadyShown = false
    try {
      alreadyShown = localStorage.getItem('oauthSignIn') === '1'
    } catch {
      // Ignore storage access errors in restricted contexts.
    }
    if (this.show === '1' && !alreadyShown) {
      const { default: Swal } = await import('sweetalert2')
      await Swal.fire({
        title: this.infoTitle,
        html: this.infoText,
        showCancelButton: false,
        allowOutsideClick: false,
        confirmButtonText: this.infoConfirm,
        icon: 'info',
        customClass: {
          confirmButton: 'btn btn-primary',
        },
        buttonsStyling: false,
      })
      try {
        localStorage.setItem('oauthSignIn', '1')
      } catch {
        // Ignore storage write errors.
      }
    }
  }
}
