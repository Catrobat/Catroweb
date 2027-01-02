import 'external-svg-loader'
import { ApiFetch } from '../Api/ApiHelper'
import { escapeAttr, escapeHtml } from '../Components/HtmlEscape'
import { getPageLocales } from '../Components/PageLocale'
import { clearSidebarBadge } from '../Layout/BadgeCache'
import { SnackbarDuration, showSnackbar } from '../Layout/Snackbar'
import { achievementBadgeHtml } from './AchievementBadge'

import '../Components/TabBar'

import './Achievements.css'

let baseUrl
let popupBackgroundSvg
let trans

document.addEventListener('DOMContentLoaded', () => {
  const container = document.querySelector('.js-achievements')
  if (!container) {
    return
  }

  baseUrl = container.dataset.baseUrl
  popupBackgroundSvg = container.dataset.popupBackgroundSvg
  trans = {
    popupTitle: container.dataset.transPopupTitle,
    popupSubtitle: container.dataset.transPopupSubtitle,
    popupConfirm: container.dataset.transPopupConfirm,
    mostRecentTitle: container.dataset.transMostRecentTitle,
    xOutOfY: container.dataset.transXOutOfY,
    unlockedEmpty: container.dataset.transUnlockedEmpty,
    lockedEmpty: container.dataset.transLockedEmpty,
    somethingWentWrong: container.dataset.transSomethingWentWrong,
  }

  fetchAchievements()
})

function fetchAchievements() {
  new ApiFetch(`${baseUrl}/api/achievements`, 'GET', undefined, 'json')
    .run()
    .then((data) => {
      removeSkeletons()
      renderUnlockedAchievements(data.unlocked || [])
      renderLockedAchievements(data.locked || [])
      renderMostRecentSection(data)
      updateEmptyStates(data)

      if (data.show_animation && data.most_recent) {
        showNewAchievementAnimation(data.most_recent)
      }
    })
    .catch((error) => {
      removeSkeletons()
      console.error('Failed to load achievements:', error)
      showSnackbar('#share-snackbar', trans.somethingWentWrong, SnackbarDuration.error)
    })
}

function removeSkeletons() {
  document.querySelectorAll('.js-skeleton').forEach((el) => {
    el.remove()
  })
}

function renderUnlockedAchievements(achievements) {
  const wrapper = document.getElementById('unlocked-achievements')
  if (!wrapper) {
    return
  }

  const fragment = document.createDocumentFragment()
  achievements.forEach((achievement) => {
    fragment.appendChild(createUnlockedAchievementElement(achievement))
  })
  wrapper.appendChild(fragment)
}

function renderLockedAchievements(achievements) {
  const wrapper = document.getElementById('locked-achievements')
  if (!wrapper) {
    return
  }

  const fragment = document.createDocumentFragment()
  achievements.forEach((achievement) => {
    fragment.appendChild(createLockedAchievementElement(achievement))
  })
  wrapper.appendChild(fragment)
}

function createUnlockedAchievementElement(achievement) {
  const div = document.createElement('div')
  div.className = 'achievement'
  div.innerHTML =
    '<div class="achievement__badge achievement__badge--tab">' +
    achievementBadgeHtml(achievement, 'tab') +
    '</div>' +
    '<p class="achievement__badge__text">' +
    escapeHtml(achievement.description) +
    '</p>'
  return div
}

function createLockedAchievementElement(achievement) {
  const div = document.createElement('div')
  div.className = 'achievement'
  div.innerHTML =
    '<div class="achievement__badge achievement__badge--tab">' +
    '<svg class="achievement__badge__coin achievement__badge__coin--tab"' +
    ' width="100%" height="100%"' +
    ' data-src="' +
    escapeAttr(achievement.badge_locked_svg_path) +
    '" data-unique-ids="disabled"></svg>' +
    '</div>' +
    '<p class="achievement__badge__text">' +
    escapeHtml(achievement.description) +
    '</p>'
  return div
}

function renderMostRecentSection(data) {
  if (!data.most_recent) {
    return
  }

  const achievement = data.most_recent
  const tabBar = document.querySelector('md-tabs')
  if (!tabBar) {
    return
  }

  const section = document.createElement('div')
  section.id = 'most-recent-achievement'
  section.className = 'mb-4'

  const xOutOfYText = trans.xOutOfY
    .replace('__UNLOCKED__', data.unlocked_count)
    .replace('__TOTAL__', data.total_count)

  section.innerHTML =
    '<h2>' +
    escapeHtml(trans.mostRecentTitle) +
    '</h2>' +
    '<div class="mt-4 mb-4 achievement-top__wrapper">' +
    '<div class="achievement__badge achievement__badge--top">' +
    achievementBadgeHtml(achievement, 'top') +
    '</div>' +
    '<div class="achievement-top__text-wrapper">' +
    '<div>' +
    escapeHtml(achievement.description) +
    '</div>' +
    '<div>' +
    escapeHtml(formatUnlockDate(data.most_recent_unlocked_at)) +
    '</div>' +
    '<div>' +
    escapeHtml(xOutOfYText) +
    '</div>' +
    '</div>' +
    '</div>'

  tabBar.parentNode.insertBefore(section, tabBar)
}

// The API sends a calendar day (Y-m-d). Formatted in UTC, so no time zone moves it to the day before.
function formatUnlockDate(day) {
  if (!day) return ''
  return new Date(day).toLocaleDateString(getPageLocales(), {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
    timeZone: 'UTC',
  })
}

function updateEmptyStates(data) {
  const noUnlocked = document.getElementById('no-unlocked-achievements')
  if (noUnlocked) {
    if (!data.unlocked || data.unlocked.length === 0) {
      noUnlocked.textContent = trans.unlockedEmpty
      noUnlocked.classList.remove('d-none')
      noUnlocked.classList.add('d-block')
    }
  }

  const noLocked = document.getElementById('no-locked-achievements')
  if (noLocked) {
    if (!data.locked || data.locked.length === 0) {
      noLocked.textContent = trans.lockedEmpty
      noLocked.classList.remove('d-none')
      noLocked.classList.add('d-block')
    }
  }
}

async function showNewAchievementAnimation(achievement) {
  const { default: Swal } = await import('sweetalert2')
  Swal.fire({
    html: getNewAchievementAnimationHtml(achievement),
    customClass: {
      htmlContainer: 'popup__new-achievement',
      confirmButton: 'btn btn-primary',
    },
    confirmButtonText: trans.popupConfirm,
    buttonsStyling: false,
    allowOutsideClick: false,
  }).then((result) => {
    if (result.value) {
      markAchievementsAsRead()
    }
  })
}

function getNewAchievementAnimationHtml(achievement) {
  return (
    '<svg class="popup__new-achievement__background" ' +
    'data-src="' +
    escapeAttr(popupBackgroundSvg) +
    '" data-unique-ids="disabled">' +
    '<h2 class="h1">' +
    escapeHtml(trans.popupTitle) +
    '</h2>' +
    '<h3>' +
    escapeHtml(trans.popupSubtitle) +
    '</h3>' +
    '<div class="achievement__badge achievement__badge--popup">' +
    achievementBadgeHtml(achievement, 'popup') +
    '</div>'
  )
}

function markAchievementsAsRead() {
  new ApiFetch(`${baseUrl}/api/achievements/read`, 'PUT')
    .run()
    .then(() => clearSidebarBadge('sidebar_badge--unseen-achievements'))
    .catch((error) => {
      console.error('Failed to mark achievements as read:', error)
    })
}
