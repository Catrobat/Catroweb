import './BroadcastNotification.css'

function broadcastNotification() {
  const container = document.querySelector('[data-api-url]')
  if (!container) return

  const apiUrl = container.dataset.apiUrl

  const resultBox = document.querySelector('.resultBox')
  const msgInput = document.querySelector('#msg')
  if (!resultBox || !msgInput) return

  function setResult(text, isSuccess) {
    resultBox.classList.remove(isSuccess ? 'error' : 'success')
    resultBox.classList.add(isSuccess ? 'success' : 'error')
    resultBox.textContent = text
  }

  document.querySelectorAll('.btn').forEach((button) => {
    button.addEventListener('click', () => {
      resultBox.textContent = ''

      const message = msgInput.value.trim()
      if (!message) {
        setResult('Message must not be empty.', false)
        return
      }

      button.disabled = true

      fetch(apiUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ message, _token: container.dataset.csrfToken }),
      })
        .then((response) => response.json().then((data) => ({ ok: response.ok, data })))
        .then(({ ok, data }) => {
          if (ok) {
            setResult(`Notifications sent to ${data?.count ?? 0} users.`, true)
          } else {
            setResult(data?.error || 'An error occurred.', false)
          }
        })
        .catch((error) => {
          console.error('Error:', error)
          setResult('Error sending notification.', false)
        })
        .finally(() => {
          button.disabled = false
        })
    })
  })
}

document.addEventListener('DOMContentLoaded', () => {
  broadcastNotification()
})
