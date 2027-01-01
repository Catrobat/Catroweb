import './Snackbar.css'

export const SnackbarDuration = {
  short: 4500,
  long: 7500,
  error: 10000,
}

export function showSnackbar(id, text = '', duration = SnackbarDuration.short) {
  const snackbar = document.querySelector(id)
  const snackbarLabel = document.querySelector(`${id}-label`)

  if (!snackbar || !snackbarLabel) return

  // When multiple snackbar updates are necessary, they should appear one at a time.
  // A faded out one still counts until hideSnackbar() removes it: its pending timer would hide the next message.
  const allSnacks = document.querySelectorAll('.mdc-snackbar')
  const visibleSnacks = Array.from(allSnacks).filter(
    (snack) => window.getComputedStyle(snack).display !== 'none',
  ).length

  if (visibleSnacks > 0) {
    window.setTimeout(() => {
      showSnackbar(id, text, duration)
    }, 250)
    return
  }

  snackbarLabel.textContent = text
  snackbarLabel.style.visibility = 'visible'
  snackbar.style.display = 'block'
  snackbar.style.opacity = '1'
  snackbar.children[0].style.opacity = '1'

  // Add dismiss button for longer/error messages
  let dismissBtn = snackbar.querySelector('.snackbar-dismiss')
  if (dismissBtn) {
    dismissBtn.remove()
  }

  if (duration >= SnackbarDuration.error) {
    dismissBtn = document.createElement('button')
    dismissBtn.className = 'snackbar-dismiss'
    dismissBtn.textContent = '\u2715'
    dismissBtn.setAttribute('aria-label', 'Dismiss')
    snackbar.children[0].appendChild(dismissBtn)
    dismissBtn.addEventListener('click', () => hideSnackbar(snackbar))
  }

  const hideTimer = setTimeout(() => hideSnackbar(snackbar), duration)

  // Store timer reference so dismiss can clear it
  snackbar._hideTimer = hideTimer
}

// Replaces whatever the snackbar shows right away, e.g. a progress message by its outcome, instead of queueing behind it.
export function replaceSnackbar(id, text = '', duration = SnackbarDuration.short) {
  const snackbar = document.querySelector(id)
  if (snackbar) {
    clearTimeout(snackbar._hideTimer)
    clearTimeout(snackbar._fadeTimer)
    snackbar._hideTimer = null
    snackbar.style.opacity = '0'
    snackbar.style.display = 'none'
  }
  showSnackbar(id, text, duration)
}

function hideSnackbar(snackbar) {
  clearTimeout(snackbar._fadeTimer)
  if (snackbar._hideTimer) {
    clearTimeout(snackbar._hideTimer)
    snackbar._hideTimer = null
  }
  snackbar.style.opacity = '0'
  snackbar._fadeTimer = setTimeout(() => {
    snackbar.style.display = 'none'
    const dismissBtn = snackbar.querySelector('.snackbar-dismiss')
    if (dismissBtn) {
      dismissBtn.remove()
    }
  }, 400)
}
