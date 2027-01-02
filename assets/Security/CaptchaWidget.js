/**
 * Initializes a Cap CAPTCHA widget inside the given container.
 * The widget script loads in the background, but the returned handle works right away:
 * destroying it before the script has loaded keeps the widget from being added at all.
 * If the script fails to load, the error box of Security/Captcha.html.twig is shown instead.
 *
 * @param {string} apiEndpoint - The Cap API endpoint URL
 * @param {string} containerId - DOM element ID for the widget container
 * @returns {{getToken: () => string, reset: () => void, destroy: () => void}}
 */
export function initCaptchaWidget(apiEndpoint, containerId = 'captcha-container') {
  let token = ''
  let widget = null
  let destroyed = false

  const container = document.getElementById(containerId)
  if (container) {
    const addWidget = () => {
      if (destroyed) return

      widget = document.createElement('cap-widget')
      widget.setAttribute('data-cap-api-endpoint', apiEndpoint)
      widget.addEventListener('solve', (e) => {
        token = e.detail.token
      })
      // Fired by reset(), and by the widget itself when the token expires.
      widget.addEventListener('reset', () => {
        token = ''
      })
      // cap.js dispatches a bubbling CustomEvent('error', ...) on network failures.
      // Without this it bubbles to window and trips Bugsnag's global 'error' listener
      // (reported as "InvalidError: window onerror received a non-error").
      widget.addEventListener('error', (e) => {
        e.stopPropagation()
        console.warn('[captcha] widget error', e.detail)
      })
      container.appendChild(widget)
    }
    const showLoadError = (error) => {
      if (destroyed) return

      document.getElementById('captcha-load-error').hidden = false
      // Handled here, so without this Bugsnag would not hear about it
      reportError(error)
    }
    import('@cap.js/widget').then(addWidget, showLoadError)
  }

  return {
    getToken: () => token,
    // A solved widget stays locked: without this, a new token needs a page reload.
    reset: () => widget?.reset(),
    destroy: () => {
      destroyed = true
      widget?.remove()
    },
  }
}
