/**
 * Initializes a Cap CAPTCHA widget inside the given container.
 * Returns a getter function that retrieves the current token.
 *
 * @param {string} apiEndpoint - The Cap API endpoint URL
 * @param {string} containerId - DOM element ID for the widget container
 * @returns {Promise<{getToken: () => string, reset: () => void, destroy: () => void}>}
 */
export async function initCaptchaWidget(apiEndpoint, containerId = 'captcha-container') {
  let token = ''

  const container = document.getElementById(containerId)
  if (!container) {
    return { getToken: () => token, reset: () => {}, destroy: () => {} }
  }

  await import('@cap.js/widget')
  const widget = document.createElement('cap-widget')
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

  return {
    getToken: () => token,
    // A solved widget stays locked: without this, a new token needs a page reload.
    reset: () => widget.reset(),
    destroy: () => widget.remove(),
  }
}
