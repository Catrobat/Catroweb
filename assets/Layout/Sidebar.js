import { ApiFetch } from '../Api/ApiHelper'
import { BadgeCache } from './BadgeCache'

import './Sidebar.css'

const sidebar = document.getElementById('sidebar')
const sidebarJs = document.querySelector('.js-sidebar')

const sidebarToggleBtn = document.getElementById('top-app-bar__btn-sidebar-toggle')

const BADGE_ERROR_RETRY = 60000 // 60 seconds

document.addEventListener('DOMContentLoaded', () => {
  initSidebarBadges()
  setClickListener()
  initSidebarSwipe()
})

function initSidebarBadges() {
  if (document.querySelector('.js-user-state').dataset.isUserLoggedIn === 'true') {
    updateBadge(
      `${sidebarJs.dataset.baseUrl}/api/notifications/count`,
      'sidebar_badge--unseen-notifications',
      'total',
    )

    updateBadge(
      `${sidebarJs.dataset.baseUrl}/api/achievements/count`,
      'sidebar_badge--unseen-achievements',
      'count',
    )
  }
}

function displayBadge(badge, count, maxAmountToFetch) {
  if (count > 0) {
    badge.innerHTML = count <= maxAmountToFetch ? count.toString() : `${maxAmountToFetch}+`
    badge.style.display = 'block'
  } else {
    badge.innerHTML = ''
    badge.style.display = 'none'
  }
}

function updateBadge(
  url,
  badgeID,
  countField = 'count',
  maxAmountToFetch = 99,
  refreshRate = 300000, // 5 minutes
) {
  const badge = document.getElementById(badgeID)
  if (!badge) {
    return
  }

  const acknowledgment = BadgeCache.getAcknowledgment(badgeID)
  const cachedCount = BadgeCache.get(badgeID)
  if (cachedCount !== null) {
    displayBadge(badge, cachedCount, maxAmountToFetch)
    setTimeout(updateBadge, refreshRate, url, badgeID, countField, maxAmountToFetch, refreshRate)
    return
  }

  new ApiFetch(url)
    .generateAuthenticatedFetch()
    .then((response) => {
      if (!response.ok) throw new Error(`HTTP ${response.status}`)
      return response.json()
    })
    .then((data) => {
      // Discard responses that started before a mark-as-read, even after the cache expires.
      if (acknowledgment !== BadgeCache.getAcknowledgment(badgeID)) {
        const latestCount = BadgeCache.get(badgeID)
        displayBadge(badge, latestCount ?? 0, maxAmountToFetch)
        setTimeout(
          updateBadge,
          latestCount === null ? 0 : refreshRate,
          url,
          badgeID,
          countField,
          maxAmountToFetch,
          refreshRate,
        )
        return
      }
      const count = data[countField]
      BadgeCache.set(badgeID, count, acknowledgment)
      displayBadge(badge, count, maxAmountToFetch)
      setTimeout(updateBadge, refreshRate, url, badgeID, countField, maxAmountToFetch, refreshRate)
    })
    .catch((error) => {
      console.error('Unable to update sidebar badge! Error: ', error)
      setTimeout(
        updateBadge,
        BADGE_ERROR_RETRY,
        url,
        badgeID,
        countField,
        maxAmountToFetch,
        refreshRate,
      )
    })
}

const fnCloseSidebar = () => {
  window.history.back() // to remove pushed state
}
const fnCloseSidebarInternal = () => {
  window.removeEventListener('popstate', fnCloseSidebarInternal)
  sidebar.classList.remove('active')
  sidebarToggleBtn?.setAttribute('aria-expanded', 'false')
  sidebarToggleBtn?.focus()
}
const fnCloseSidebarDesktop = () => {
  sidebar.classList.add('inactive')
  document.body.classList.remove('body-with-sidebar')
  sidebarToggleBtn?.setAttribute('aria-expanded', 'false')
  sidebarToggleBtn?.focus()
}
const fnOpenSidebar = () => {
  sidebar.classList.add('active')
  sidebarToggleBtn?.setAttribute('aria-expanded', 'true')
  window.history.pushState('sidebar-open', null, '')
  window.addEventListener('popstate', fnCloseSidebarInternal)
  const focusable = sidebar.querySelectorAll('a, button, [tabindex]:not([tabindex="-1"])')
  if (focusable.length) focusable[0].focus()
}
const fnOpenSidebarDesktop = () => {
  sidebar.classList.remove('inactive')
  document.body.classList.add('body-with-sidebar')
  sidebarToggleBtn?.setAttribute('aria-expanded', 'true')
  const focusable = sidebar.querySelectorAll('a, button, [tabindex]:not([tabindex="-1"])')
  if (focusable.length) focusable[0].focus()
}

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') {
    // Escape belongs to what is open above the sidebar: a menu or picker that handled the key, or a dialog or
    // modal. A closing Bootstrap modal has lost its `show` class by now, so ask where the key came from.
    if (e.defaultPrevented || e.target.closest?.('.modal')) return
    if (document.querySelector('dialog[open]')) return
    if (window.innerWidth < 768 && sidebar.classList.contains('active')) {
      fnCloseSidebar()
    } else if (window.innerWidth >= 768 && !sidebar.classList.contains('inactive')) {
      fnCloseSidebarDesktop()
    }
  }
})

function setClickListener() {
  if (window.innerWidth >= 768) {
    sidebarToggleBtn?.setAttribute('aria-expanded', 'true')
  }

  sidebarToggleBtn?.addEventListener('click', () => {
    if (window.innerWidth < 768) {
      // mobile mode
      if (sidebar.classList.contains('active')) {
        fnCloseSidebar()
      } else {
        fnOpenSidebar()
      }
    } else {
      // desktop mode
      if (sidebar.classList.contains('inactive')) {
        fnOpenSidebarDesktop()
      } else {
        fnCloseSidebarDesktop()
      }
    }
  })

  document.getElementById('sidebar-overlay').addEventListener('click', fnCloseSidebar)
}

function initSidebarSwipe() {
  const sidebarWidth = sidebar.offsetWidth
  const sidebarOverlay = document.querySelector('#sidebar-overlay')

  let curX = null
  let startTime = null
  let startX = null
  let startY = null

  let opening = false
  let closing = false

  let desktop = false

  const touchThreshold = 25 // area where touch is possible
  const isRtl = document.documentElement.dir === 'rtl'
  // Distance of a touch from the edge the sidebar slides in from (the left, or the right in right-to-left languages)
  const edgeX = (touch) => (isRtl ? window.innerWidth - touch.pageX : touch.pageX)

  function refreshSidebar() {
    const left = curX >= sidebarWidth ? 0 : curX - sidebarWidth
    sidebar.style.transition = 'none'
    sidebar.style.insetInlineStart = `${left}px`
    // A dragged sidebar must be visible while it is still closed (visibility: hidden in the CSS)
    sidebar.style.visibility = 'visible'
    if (!desktop) {
      const opacity = curX >= sidebarWidth ? 1 : curX / sidebarWidth
      sidebarOverlay.style.transition = 'all 10ms ease-in-out'
      sidebarOverlay.style.display = 'block'
      sidebarOverlay.style.opacity = opacity.toString()
    }
  }

  document.addEventListener('touchstart', (e) => {
    curX = null
    closing = false
    opening = false

    if (e.touches.length === 1) {
      const touch = e.touches[0]

      desktop = window.innerWidth >= 768

      const sidebarOpened =
        (desktop && !sidebar.classList.contains('inactive')) ||
        (!desktop && sidebar.classList.contains('active'))
      if (sidebarOpened) {
        curX = edgeX(touch)
        startX = edgeX(touch)
        startY = touch.pageY
        startTime = Date.now()
        closing = true
      } else {
        if (edgeX(touch) < touchThreshold) {
          curX = edgeX(touch)
          startX = edgeX(touch)
          startY = touch.pageY
          startTime = Date.now()
          opening = true
          refreshSidebar()
        }
      }
    }
  })

  document.addEventListener('touchmove', (e) => {
    if (e.touches.length === 1 && (closing || opening) && curX) {
      curX = edgeX(e.touches[0])

      if (closing) {
        const touchY = e.touches[0].pageY
        const yDiff = Math.abs(touchY - startY)
        const xDiff = Math.abs(curX - startX)

        if (xDiff > yDiff * 1.25) {
          refreshSidebar()
        } else {
          reset()
        }
      } else {
        refreshSidebar()
      }
    }
  })

  document.addEventListener('touchend', (e) => {
    if (e.changedTouches.length === 1 && (closing || opening) && curX && startTime) {
      const touchX = edgeX(e.changedTouches[0])
      const touchY = e.changedTouches[0].pageY
      const timeDiff = Date.now() - startTime
      const slow = timeDiff > 100 // 100 ms

      if (closing) {
        if (
          (slow && touchX < sidebarWidth / 2) ||
          (!slow &&
            touchX < sidebarWidth &&
            touchX < startX &&
            Math.abs(startX - touchX) > Math.abs(startY - touchY))
        ) {
          if (desktop) {
            fnCloseSidebarDesktop()
          } else {
            fnCloseSidebar()
          }
        }
      } else if (opening) {
        if (
          (slow && touchX > sidebarWidth / 2) ||
          (!slow &&
            touchX > touchThreshold &&
            touchX > startX &&
            Math.abs(startX - touchX) > Math.abs(startY - touchY))
        ) {
          if (desktop) {
            fnOpenSidebarDesktop()
          } else {
            fnOpenSidebar()
          }
        }
      }
    }

    reset()
  })

  function reset() {
    sidebar.style.insetInlineStart = ''
    sidebar.style.visibility = ''
    sidebar.style.transition = ''
    sidebarOverlay.style.display = ''
    sidebarOverlay.style.opacity = ''
    sidebarOverlay.style.transition = ''
    curX = null
    startTime = null
    startX = null
    startY = null

    opening = false
    closing = false

    desktop = false
  }
}

document.addEventListener('DOMContentLoaded', () => {
  const languageButton = document.querySelector('#btn-language')
  if (!languageButton) {
    return
  }
  const languageMenu = document.querySelector('.language-body')
  if (!languageMenu) {
    return
  }

  languageButton.addEventListener('click', () => {
    if (!languageMenu.open) {
      languageMenu.showModal()
      document.body.style.overflow = 'hidden'
    }
  })
})
