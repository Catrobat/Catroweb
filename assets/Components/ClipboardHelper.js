/**
 * Try native sharing first, then fall back to copying the link.
 * The success callback is only invoked when the link was actually copied.
 */
export async function shareOrCopy(url, onSuccess = () => {}, onFailure = showCopyFailure) {
  if (navigator.share) {
    try {
      await navigator.share({ url })
      return
    } catch (error) {
      if (error.name === 'AbortError') return
    }
  }

  if (await copyToClipboard(url)) {
    return onSuccess()
  }
  return onFailure()
}

/**
 * Pass the modal as container when copying from inside one: its focus trap would take the focus
 * from a textarea outside of it, and nothing would be copied.
 */
export async function copyToClipboard(text, container = document.body) {
  if (navigator.clipboard?.writeText) {
    try {
      await navigator.clipboard.writeText(text)
      return true
    } catch {
      // The Clipboard API may be blocked by the browser.
    }
  }

  return fallbackCopy(text, container)
}

function fallbackCopy(text, container) {
  const focused = document.activeElement
  const textarea = document.createElement('textarea')
  textarea.value = text
  textarea.style.position = 'fixed'
  textarea.style.opacity = '0'
  container.appendChild(textarea)

  try {
    textarea.select()
    return document.execCommand('copy')
  } catch {
    return false
  } finally {
    textarea.remove()
    try {
      focused?.focus({ preventScroll: true })
    } catch {
      // The previous element may have been removed while copying.
    }
  }
}

function showCopyFailure() {
  const message = document.getElementById('share-snackbar')?.dataset.transClipboardFail
  return import('../Layout/Snackbar').then(({ showSnackbar, SnackbarDuration }) => {
    showSnackbar(
      '#share-snackbar',
      message || 'Failed to copy link to clipboard!',
      SnackbarDuration.error,
    )
  })
}
