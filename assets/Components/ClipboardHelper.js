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

export async function copyToClipboard(text) {
  if (navigator.clipboard?.writeText) {
    try {
      await navigator.clipboard.writeText(text)
      return true
    } catch {
      // The Clipboard API may be blocked by the browser.
    }
  }

  return fallbackCopy(text)
}

function fallbackCopy(text) {
  const textarea = document.createElement('textarea')
  textarea.value = text
  textarea.style.position = 'fixed'
  textarea.style.opacity = '0'
  document.body.appendChild(textarea)

  try {
    textarea.select()
    return document.execCommand('copy')
  } catch {
    return false
  } finally {
    textarea.remove()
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
