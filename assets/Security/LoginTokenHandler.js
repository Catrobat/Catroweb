/**
 * The app's WebView opens the login page with ?app_handoff_challenge=<base64url SHA-256 of its code_verifier> when the
 * app has no session of its own. Answers the challenge, or null when there is none or it is malformed.
 */
export function readHandoffChallenge(search) {
  const challenge = new URLSearchParams(search).get('app_handoff_challenge')
  return challenge !== null && /^[A-Za-z0-9_-]{43}$/.test(challenge) ? challenge : null
}

/** The target URL with the handoff code in the fragment: the app catches it, the server never sees it. */
export function withHandoffCode(target, code) {
  return `${target.split('#')[0]}#app_handoff_code=${encodeURIComponent(code)}`
}

/** Only a 401 is about the sign-in itself; its error_code says when the password was not the reason. */
function loginErrorType(status, body) {
  if (status !== 401) return 'error'
  if (body?.error_code === 'account_suspended') return 'suspended'
  if (body?.error_code === 'too_many_login_attempts') return 'throttled'
  return 'invalid'
}

export class LoginTokenHandler {
  constructor() {
    const routingDataset = document.getElementById('js-api-routing').dataset
    this.indexPath = routingDataset.index
    this.authenticationPath = routingDataset.authentication
    this.handoffPath = routingDataset.restoreCredentialsHandoff
  }

  getRedirectUri() {
    const targetPath = document.getElementById('target-path')
    const rawValue =
      targetPath && typeof targetPath.value === 'string' ? targetPath.value.trim() : ''

    // Only use a provided target path if it results in a safe same-origin HTTP(S) URL.
    if (rawValue !== '') {
      try {
        // The URL constructor resolves relative paths against the current origin and
        // also handles absolute URLs, allowing the same-origin check to be the security boundary.
        const url = new URL(rawValue, window.location.origin)
        // Enforce same origin and restrict to HTTP(S) protocols to prevent open redirects.
        const isSameOrigin = url.origin === window.location.origin
        const isHttpProtocol = url.protocol === 'http:' || url.protocol === 'https:'
        if (isSameOrigin && isHttpProtocol) {
          // The absolute URL: a bare pathname starting with // would be read as another host.
          return url.href
        }
      } catch {
        // If URL construction fails, fall through to the safe default.
      }
    }

    return this.indexPath
  }

  initListeners() {
    document.getElementById('login-form').addEventListener('submit', (event) => {
      event.preventDefault()
      this.login({
        username: document.getElementById('username').value,
        password: document.getElementById('password').value,
      })
    })
  }

  login(data) {
    if (this.loginPending) return
    this.loginPending = true
    return fetch(this.authenticationPath, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Auth-Mode': 'cookie',
      },
      body: JSON.stringify(data),
    })
      .then((response) => {
        if (!response.ok) {
          return response
            .json()
            .catch(() => null)
            .then((body) => {
              this.showLoginError(loginErrorType(response.status, body))
            })
        }

        return this.redirectAfterLogin()
      })
      .catch(() => {
        this.showLoginError('error')
      })
      .finally(() => {
        this.loginPending = false
      })
  }

  async redirectAfterLogin() {
    const target = this.getRedirectUri()
    const challenge = readHandoffChallenge(window.location.search)
    if (challenge !== null && this.handoffPath) {
      try {
        // A short-lived code for the app, bound to its challenge; the web session's own tokens never leave the cookies.
        const response = await fetch(this.handoffPath, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
          body: JSON.stringify({ code_challenge: challenge }),
        })
        if (response.ok) {
          const body = await response.json()
          window.location.href = withHandoffCode(target, body.handoff_code)
          return
        }
      } catch {
        // The web login worked; the app just signs in another way.
      }
    }

    window.location.href = target
  }

  showLoginError(type) {
    const alertAuthError = document.getElementById('login-auth-error')
    if (alertAuthError) {
      alertAuthError.style.display = 'none'
    }

    const alerts = {
      invalid: 'login-alert',
      suspended: 'login-alert-suspended',
      throttled: 'login-alert-throttled',
      error: 'login-alert-error',
    }
    for (const [alertType, id] of Object.entries(alerts)) {
      const alert = document.getElementById(id)
      if (alert) {
        alert.style.display = alertType === type ? 'block' : 'none'
      }
    }
  }
}
