import { withDisabledButton } from '../../Components/PendingButton'
import './SendMail.css'

function adminMail() {
  const sendBtn = document.querySelector('.btn-send')
  const previewBtn = document.querySelector('.btn-preview')
  const usernameInput = document.querySelector('#username')
  const subjectInput = document.querySelector('#subject')
  const titleInput = document.querySelector('#title')
  const messageInput = document.querySelector('#message-content')
  const templateSelect = document.querySelector('#template-select')
  const resultBox = document.querySelector('.result-box')

  const subjectGroup = document.querySelector('#subject-group')
  const titleGroup = document.querySelector('#title-group')
  const contentGroup = document.querySelector('#content-group')

  if (!sendBtn || !previewBtn || !templateSelect) {
    console.error('SendMail: required elements not found')
    return
  }

  function updateFieldVisibility() {
    const isBasic = templateSelect.value === 'basic'
    if (subjectGroup) subjectGroup.style.display = isBasic ? '' : 'none'
    if (titleGroup) titleGroup.style.display = isBasic ? '' : 'none'
    if (contentGroup) contentGroup.style.display = isBasic ? '' : 'none'
  }

  templateSelect.addEventListener('change', updateFieldVisibility)
  updateFieldVisibility()

  function showResult(message, isSuccess) {
    if (!resultBox) return
    resultBox.style.display = ''
    resultBox.classList.remove('error', 'success')
    resultBox.classList.add(isSuccess ? 'success' : 'error')
    resultBox.textContent = message
  }

  function sendMail() {
    const username = usernameInput?.value || ''
    if (!username) {
      showResult('Please enter a username', false)
      return
    }
    const subject = subjectInput?.value || ''
    const title = titleInput?.value || ''
    const message = messageInput?.value || ''
    const template = templateSelect.value
    const body = new URLSearchParams({
      username,
      template,
      subject,
      title,
      message,
      _sonata_csrf_token: document.querySelector('.send-mail-page').dataset.csrfToken,
    })

    return withDisabledButton(sendBtn, () =>
      fetch('send', { method: 'POST', body })
        .then(async (response) => {
          if (
            response.ok ||
            response.status === 404 ||
            response.status === 400 ||
            response.status === 503
          ) {
            return { ok: response.ok, text: await response.text() }
          }
          throw new Error(`Error sending mail: ${response.statusText}`)
        })
        .then(({ ok, text }) => {
          const isSuccess = ok && text && text.length >= 2 && text.substring(0, 2) === 'OK'
          showResult(text, isSuccess)
        })
        .catch((error) => {
          console.error(error)
          showResult('Error sending mail', false)
        }),
    )
  }

  function previewMail() {
    const username = usernameInput?.value || ''
    if (!username) {
      showResult('Please enter a username to preview', false)
      return
    }
    const subject = subjectInput?.value || ''
    const title = titleInput?.value || ''
    const message = messageInput?.value || ''
    const template = templateSelect.value
    const url = `preview?username=${encodeURIComponent(username)}&subject=${encodeURIComponent(subject)}&title=${encodeURIComponent(title)}&message=${encodeURIComponent(message)}&template=${encodeURIComponent(template)}`
    window.open(url, '_blank', 'noopener,noreferrer')
  }

  sendBtn.addEventListener('click', sendMail)
  previewBtn.addEventListener('click', previewMail)
}

document.readyState === 'loading'
  ? document.addEventListener('DOMContentLoaded', adminMail)
  : adminMail()
