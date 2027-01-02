import '@material/web/chips/chip-set.js'
import '@material/web/chips/filter-chip.js'
import { ApiFetch } from '../Api/ApiHelper'
import { escapeAttr, escapeHtml } from '../Components/HtmlEscape'
import { clearSidebarBadge } from '../Layout/BadgeCache'
import { buildPictureHTML } from '../Layout/ImageVariants'
import { SnackbarDuration, showSnackbar } from '../Layout/Snackbar'
import './NotificationsPage.css'

const TAB_CONFIG = [
  { chipId: 'all-notif', paneId: 'notifications', type: 'all', prefix: 'catro-notification-' },
  {
    chipId: 'follow-notif',
    paneId: 'follow-notifications',
    type: 'follow',
    prefix: 'follow-notification-',
  },
  {
    chipId: 'comment-notif',
    paneId: 'comment-notifications',
    type: 'comment',
    prefix: 'comment-notification-',
  },
  {
    chipId: 'reaction-notif',
    paneId: 'reaction-notifications',
    type: 'reaction',
    prefix: 'reaction-notification-',
  },
  {
    chipId: 'remix-notif',
    paneId: 'remix-notifications',
    type: 'remix',
    prefix: 'remix-notification-',
  },
  {
    chipId: 'studio-notif',
    paneId: 'studio-notifications',
    type: 'studio',
    prefix: 'studio-notification-',
  },
  {
    chipId: 'project-notif',
    paneId: 'project-notifications',
    type: 'project',
    prefix: 'project-notification-',
  },
]

document.addEventListener('DOMContentLoaded', () => {
  const notificationsElement = document.querySelector('.js-notifications')
  const userNotifications = new UserNotifications(
    notificationsElement.dataset.baseUrl,
    notificationsElement.dataset.somethingWentWrongError,
    notificationsElement.dataset.notificationsClearError,
    notificationsElement.dataset.notificationsUnauthorizedError,
    notificationsElement.dataset.profilePath,
    notificationsElement.dataset.projectPath,
    notificationsElement.dataset.imgAsset,
    notificationsElement.dataset.unknownUser,
    notificationsElement.dataset.theme,
  )

  userNotifications.markAllRead()

  // Fetch initial "all" tab data via API
  userNotifications.fetchActiveTab()

  // Event delegation for click handling on API-rendered notifications
  document.querySelector('.tab-content').addEventListener('click', (event) => {
    // Keep every link native, including sender and project links inside the message.
    if (event.target.closest('a[href]')) return
    const item = event.target.closest('.notification-item')
    if (item) {
      userNotifications.redirectUser(
        item.getAttribute('data-notification-instance'),
        item.getAttribute('data-notification-redirect'),
      )
    }
  })
})

class UserNotifications {
  constructor(
    baseUrl,
    somethingWentWrongError,
    notificationsClearError,
    notificationsUnauthorizedError,
    profilePath,
    projectPath,
    imgAsset,
    unknownUser,
    theme = 'app',
  ) {
    this.activeTab = 'all'
    this.baseUrl = baseUrl
    this.markAllSeenUrl = `${baseUrl}/api/notifications/read`
    this.somethingWentWrongError = somethingWentWrongError
    this.notificationsClearError = notificationsClearError
    this.notificationsUnauthorizedError = notificationsUnauthorizedError
    this.notificationsFetchCount = 20
    this.profilePath = profilePath
    this.projectPath = projectPath
    this.imgAsset = imgAsset
    this.unknownUser = unknownUser
    this.theme = theme
    this.showMore = document.getElementById('notifications-show-more')
    this.failedTabs = new Set()
    this.settledTabs = new Set()

    this.cursors = {
      all: null,
      follow: null,
      comment: null,
      reaction: null,
      remix: null,
      studio: null,
      project: null,
    }
    this.hasMore = {
      all: true,
      follow: true,
      comment: true,
      reaction: true,
      remix: true,
      studio: true,
      project: true,
    }
    this.fetchActive = {
      all: false,
      follow: false,
      comment: false,
      reaction: false,
      remix: false,
      studio: false,
      project: false,
    }

    this.containers = {}
    for (const tab of TAB_CONFIG) {
      this.containers[tab.type] = document.getElementById(tab.paneId)
    }

    this._initListeners()
  }

  _initListeners() {
    this.showMore.addEventListener('click', () => this.fetchActiveTab())
    for (const tab of TAB_CONFIG) {
      document.getElementById(tab.chipId).addEventListener('click', (event) => {
        if (this.activeTab !== tab.type) {
          this.resetChips()
          this.selectChip(tab.chipId, tab.paneId)
          this.activeTab = tab.type
          this.fetchActiveTab()
        } else {
          // A filter chip toggles on click: cancelling the click keeps the active one selected
          event.preventDefault()
        }
      })
    }

    let scrollTicking = false
    window.addEventListener('scroll', () => {
      if (scrollTicking) return
      scrollTicking = true
      requestAnimationFrame(() => {
        const position = window.scrollY
        const bottom = document.documentElement.scrollHeight - window.innerHeight
        const pctVertical = position / bottom
        if (pctVertical >= 0.7 && !this.failedTabs.has(this.activeTab)) this.fetchActiveTab()
        scrollTicking = false
      })
    })
  }

  fetchActiveTab() {
    const { type, prefix } = TAB_CONFIG.find((tab) => tab.type === this.activeTab)
    this.updateShowMore()
    if (!this.hasMore[type] || this.fetchActive[type]) return

    const container = this.containers[type]
    this.fetchActive[type] = true
    this.updateShowMore()

    const params = new URLSearchParams({ limit: this.notificationsFetchCount, type })
    if (this.cursors[type]) {
      params.set('cursor', this.cursors[type])
    }

    new ApiFetch(`${this.baseUrl}/api/notifications?${params}`, 'GET', undefined, 'json')
      .run()
      .then((data) => {
        this._removeSkeletons(container)
        data.data.forEach((fetched) => {
          this.generateNotificationBody(fetched, prefix, container)
        })
        this.cursors[type] = data.next_cursor
        this.hasMore[type] = data.has_more
        this.updateNoNotificationsPlaceholder(type)
        this.failedTabs.delete(type)
      })
      .catch((error) => {
        this.failedTabs.add(type)
        this._removeSkeletons(container)
        this.handleError(error)
      })
      .finally(() => {
        this.fetchActive[type] = false
        this.settledTabs.add(type)
        this.updateShowMore()
      })
  }

  updateShowMore() {
    const type = this.activeTab
    this.showMore.hidden = !this.settledTabs.has(type) || !this.hasMore[type]
    this.showMore.disabled = this.fetchActive[type]
  }

  updateNoNotificationsPlaceholder(type) {
    const emptyElement = document.getElementById(`no-notif-${type}`)
    if (!emptyElement) return
    // A page can be empty after filtering even when an earlier page supplied cards.
    const empty = !this.hasMore[type] && !this.containers[type].querySelector('.notification-item')
    emptyElement.parentElement.classList.toggle('d-none', !empty)
    emptyElement.parentElement.classList.toggle('d-block', empty)
  }

  generateNotificationBody(fetched, idPrefix, container) {
    const imgLeft = this.generateNotificationImage(fetched)
    const msg = this.generateNotificationMessage(fetched)
    const notificationId = escapeAttr(idPrefix + fetched.id)
    const unreadClass = !fetched.seen ? ' notification-unread' : ''
    const notificationDot = !fetched.seen ? '<span class="dot"></span>' : ''
    const instanceType = escapeAttr(this.getInstanceType(fetched))
    const rawRedirectTarget = String(this.getRedirectTarget(fetched))
    const redirectTarget = escapeAttr(rawRedirectTarget)
    const openLink = this.generateOpenLink(fetched, rawRedirectTarget, imgLeft + msg)

    const notificationBody = `<div id="${notificationId}" class="notification-item"
          data-notification-instance="${instanceType}"
          data-notification-redirect="${redirectTarget}">
        <div class="notification-card${unreadClass}">${openLink}
          <div class="notification-avatar">${imgLeft}</div>
          <div class="notification-content">${msg}</div>
          <div class="notification-indicator">${notificationDot}</div>
        </div>
      </div>`
    container.insertAdjacentHTML('beforeend', notificationBody)
  }

  // A real link to what the row opens, for rows that have no link to it yet (a mouse click on the row already works).
  generateOpenLink(fetched, redirectTarget, contentHtml) {
    const url = this.getRedirectUrl(this.getInstanceType(fetched), redirectTarget)
    if (url === null) return ''

    const target = new URL(url, document.baseURI).href
    const template = document.createElement('template')
    template.innerHTML = contentHtml
    const linksToTarget = Array.from(template.content.querySelectorAll('a[href]')).some(
      (a) => new URL(a.getAttribute('href'), document.baseURI).href === target,
    )
    if (linksToTarget) return ''

    return `<a class="notification-open" href="${escapeAttr(url)}" aria-label="${escapeAttr(this.getPlainMessage(fetched))}"></a>`
  }

  getPlainMessage(fetched) {
    const message = String(fetched.message ?? '')
      .replace('%user_link%', () => (fetched.from ? (fetched.from_name ?? '') : this.unknownUser))
      .replace('%program_link%', () => fetched.project_name ?? '')
      .replace('%remix_program_link%', () => fetched.remixed_project_name ?? '')
    return fetched.prize ? `${message} ${fetched.prize}` : message
  }

  getInstanceType(fetched) {
    if (fetched.review_url || fetched.url) return 'review'
    if (fetched.type === 'follow' && fetched.project) return 'program'
    if (fetched.type === 'moderation' && fetched.project) return 'program'
    if (fetched.type === 'studio') return 'studio'
    if (fetched.type === 'project' && fetched.project) return 'program'
    if (fetched.type === 'project') return 'other'
    return fetched.type
  }

  getRedirectTarget(fetched) {
    if (fetched.review_url || fetched.url) {
      return this.themedUrl(fetched.review_url || fetched.url)
    }
    if (fetched.type === 'studio' && fetched.studio) return fetched.studio
    if (fetched.project) return fetched.project
    if (fetched.type === 'follow' && fetched.from) return fetched.from
    return ''
  }

  // The API builds page links for the default theme: keep the reader in the current flavor.
  themedUrl(url) {
    const prefix = `${this.baseUrl}/app/`
    return url.startsWith(prefix)
      ? `${this.baseUrl}/${this.theme}/${url.slice(prefix.length)}`
      : url
  }

  generateNotificationImage(fetched) {
    if (fetched.type === 'moderation') {
      return '<span class="material-icons notification-broadcast-icon" aria-hidden="true">flag</span>'
    }
    if (fetched.type === 'project' && !fetched.from) {
      return '<span class="material-icons notification-broadcast-icon" aria-hidden="true">auto_delete</span>'
    }
    if (fetched.from) {
      const safeFrom = encodeURIComponent(fetched.from)
      const safeName = escapeAttr(fetched.from_name || '')
      return `<a href="${this.profilePath}/${safeFrom}">
        ${buildPictureHTML(fetched.avatar, 'thumb', this.imgAsset, `class="notification-avatar-img" alt="${safeName}"`)}
      </a>`
    } else {
      let iconName = 'notifications_active'
      if (fetched.prize) {
        iconName = 'cake'
      }
      return `<span class="material-icons notification-broadcast-icon" aria-hidden="true">${iconName}</span>`
    }
  }

  generateNotificationMessage(fetched) {
    let msg = escapeHtml(fetched.message)
    if (msg.includes('%user_link%')) {
      const safeFrom = encodeURIComponent(fetched.from)
      msg = msg.replace('%user_link%', () =>
        fetched.from
          ? `<a href="${this.profilePath}/${safeFrom}">${escapeHtml(fetched.from_name)}</a>`
          : escapeHtml(this.unknownUser),
      )
    }
    if (msg.includes('%program_link%')) {
      const safeProject = encodeURIComponent(fetched.project)
      msg = msg.replace(
        '%program_link%',
        () =>
          `<a href="${this.projectPath}/${safeProject}">${escapeHtml(fetched.project_name)}</a>`,
      )
    }
    if (msg.includes('%remix_program_link%')) {
      const safeRemixed = encodeURIComponent(fetched.remixed_project)
      msg = msg.replace(
        '%remix_program_link%',
        () =>
          `<a href="${this.projectPath}/${safeRemixed}">${escapeHtml(fetched.remixed_project_name)}</a>`,
      )
    }
    if (fetched.prize) {
      msg = `<div class="message">${escapeHtml(fetched.message)}</div><div class="prize">${escapeHtml(fetched.prize)}</div>`
    }
    return msg
  }

  resetChips() {
    for (const tab of TAB_CONFIG) {
      const chip = document.getElementById(tab.chipId)
      chip.selected = false
      chip.setAttribute('aria-selected', 'false')
      chip.classList.replace('chip-selected', 'chip-default')
      document.getElementById(tab.paneId).classList.remove('show', 'active')
    }
  }

  selectChip(elementId, paneID) {
    const chip = document.getElementById(elementId)
    chip.selected = true
    chip.setAttribute('aria-selected', 'true')
    chip.classList.replace('chip-default', 'chip-selected')
    document.getElementById(paneID).classList.add('show', 'active')
  }

  getRedirectUrl(type, id) {
    // Admin notifications open the moderation queue, docs comments their page; only same-origin paths are followed.
    if (type === 'review') {
      const url = typeof id === 'string' ? new URL(id, window.location.origin) : null
      return url && url.origin === window.location.origin ? url.href : null
    }
    if (type === 'follow') {
      return 'follower'
    }
    if (['comment', 'reaction', 'remix', 'program'].includes(type)) {
      const safeId =
        typeof id === 'string' ? encodeURIComponent(id.replace(/[^A-Za-z0-9_-]/g, '')) : ''
      return `project/${safeId}`
    }
    if (type === 'studio' && id) {
      const safeId =
        typeof id === 'string' ? encodeURIComponent(id.replace(/[^A-Za-z0-9_-]/g, '')) : ''
      return `studio/${safeId}`
    }
    return null
  }

  redirectUser(type, id) {
    const url = this.getRedirectUrl(type, id)
    if (url) {
      window.location.assign(url)
    }
  }

  markAllRead() {
    // We delay marking all as read by 2 seconds to allow the user to see what's new.
    // Always sent: the badge can be hidden by a stale cached count while unread notifications exist.
    setTimeout(() => {
      new ApiFetch(this.markAllSeenUrl, 'PUT')
        .run()
        .then(() => this.hideBadge())
        .catch(() => {
          // Leave the badge alone if this background request fails.
        })
    }, 2000)
  }

  hideBadge() {
    clearSidebarBadge('sidebar_badge--unseen-notifications')
  }

  _removeSkeletons(container) {
    container.querySelectorAll('.js-skeleton').forEach((el) => {
      el.remove()
    })
  }

  handleError(error) {
    const status =
      error?.status || (error?.message && parseInt(error.message.match(/\d+/)?.[0], 10))
    if (status === 401) {
      showSnackbar('#share-snackbar', this.notificationsUnauthorizedError, SnackbarDuration.error)
      return
    }
    if (status === 404) {
      showSnackbar('#share-snackbar', this.notificationsClearError, SnackbarDuration.error)
      return
    }
    showSnackbar('#share-snackbar', this.somethingWentWrongError, SnackbarDuration.error)
  }
}
