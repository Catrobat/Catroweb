// The URL stays alive for a while: some app WebViews and download managers read the blob only after the
// click returns, and fail with "Failed to fetch" if it is revoked right away.
export const REVOKE_DELAY_MS = 60_000

export function saveBlob(blob, filename) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.style.display = 'none'
  a.href = url
  a.download = filename
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), REVOKE_DELAY_MS)
}
