import { getCookie, setCookie } from '../Security/CookieHelper'
import './LanguageMenu.css'

document.addEventListener('DOMContentLoaded', () => {
  const languageMenu = document.querySelector('.language-body')
  const cancelButton = document.querySelector('#language_button_cancel')

  cancelButton.addEventListener('click', hideLanguageMenu)
  // Also fires for Escape, which closes the native dialog without the cancel button
  languageMenu.addEventListener('close', resetLanguageMenu)
})

function hideLanguageMenu() {
  document.querySelector('.language-body').close()
}

function resetLanguageMenu() {
  document.body.style.overflow = ''

  const lang = getCookie('hl')
  const radioButtons = document.querySelectorAll('.language-option-radio')
  radioButtons.forEach((radio) => {
    if (lang != null && radio.value === lang) {
      radio.checked = true
    }
  })
  updateLanguageSelection()
}

document.addEventListener('DOMContentLoaded', () => {
  const radioButtons = document.querySelectorAll('.language-option-radio')

  radioButtons.forEach((radio) => {
    radio.addEventListener('change', () => {
      updateLanguageSelection()
    })
  })

  const okButton = document.querySelector('#language_button_ok')

  okButton.addEventListener('click', () => {
    const radioButtons = document.querySelectorAll('.language-option-radio')
    radioButtons.forEach((radio) => {
      if (radio.checked) {
        changeLanguage(radio.value)
      }
    })
    hideLanguageMenu()
  })
})

function updateLanguageSelection() {
  const radioButtons = document.querySelectorAll('.language-option-radio')

  radioButtons.forEach((radio) => {
    const label = radio.closest('.language-option')
    const checkmark = label.querySelector('.language-check')

    if (radio.checked) {
      label.classList.add('language-option-selected')
      if (!checkmark) {
        const check = document.createElement('span')
        check.className = 'language-check'
        check.textContent = '✓'
        label.appendChild(check)
      }
    } else {
      label.classList.remove('language-option-selected')
      if (checkmark) {
        checkmark.remove()
      }
    }
  })
}

function changeLanguage(lang) {
  setCookie('hl', lang)
  window.location.reload()
}
