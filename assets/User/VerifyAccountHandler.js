import AcceptLanguage from '../Api/AcceptLanguage'
import { SnackbarDuration, showSnackbar } from '../Layout/Snackbar'

export default class {
  init() {
    const routingDataset = document.getElementById('js-api-routing').dataset
    const baseUrl = routingDataset.index
    const btn = document.getElementById('btn-verify-account')
    const showError = () => {
      showSnackbar('#share-snackbar', btn.dataset.error, SnackbarDuration.error)
      btn.removeAttribute('disabled')
    }
    btn.addEventListener('click', () => {
      btn.setAttribute('disabled', 'disabled')
      fetch(`${baseUrl}verify`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          Accept: 'application/json',
          'Accept-Language': new AcceptLanguage().get(),
        },
      })
        .then((response) => {
          switch (response.status) {
            case 204:
              showSnackbar('#share-snackbar', btn.dataset.success)
              break
            case 401:
              window.location.href = `${baseUrl}login`
              break
            case 403:
              // The server allows one mail per day, so retrying is pointless: keep the button disabled
              showSnackbar('#share-snackbar', btn.dataset.failed, SnackbarDuration.error)
              break
            default:
              showError()
          }
        })
        .catch(showError)
    })
  }
}
