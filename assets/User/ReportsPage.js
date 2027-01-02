import '@material/web/chips/chip-set.js'
import '@material/web/chips/filter-chip.js'
import { ApiFetch } from '../Api/ApiHelper'
import { escapeAttr, escapeHtml } from '../Components/HtmlEscape'
import { getPageLocales } from '../Components/PageLocale'
import { showSnackbar } from '../Layout/Snackbar'
import { reportDialogTexts } from '../Moderation/ReportCategories'
import './ReportsPage.css'

const TAB_CONFIG = [
  { chipId: 'all-reports', paneId: 'reports-all', status: 'all' },
  { chipId: 'pending-reports', paneId: 'reports-pending', status: 'pending' },
  { chipId: 'accepted-reports', paneId: 'reports-accepted', status: 'accepted' },
  { chipId: 'rejected-reports', paneId: 'reports-rejected', status: 'rejected' },
]

const CONTENT_TYPE_ICONS = {
  project: 'apps',
  comment: 'comment',
  user: 'person',
  studio: 'groups',
}

document.addEventListener('DOMContentLoaded', () => {
  const reportsElement = document.querySelector('.js-reports')
  const userReports = new UserReports(
    reportsElement.dataset.baseUrl,
    reportsElement.dataset.errorMessage,
    {
      project: reportsElement.dataset.transReportProject,
      comment: reportsElement.dataset.transReportComment,
      user: reportsElement.dataset.transReportUser,
      studio: reportsElement.dataset.transReportStudio,
    },
    {
      pending: reportsElement.dataset.transPending,
      accepted: reportsElement.dataset.transAccepted,
      rejected: reportsElement.dataset.transRejected,
    },
    {
      category: reportsElement.dataset.transCategory,
      resolved: reportsElement.dataset.transResolved,
      categories: reportDialogTexts(reportsElement.dataset),
    },
  )

  userReports.fetchMore()

  for (const tab of TAB_CONFIG) {
    document.getElementById(tab.chipId).addEventListener('click', (event) => {
      if (userReports.activeTab !== tab.status) {
        userReports.resetChips()
        userReports.selectChip(tab.chipId, tab.paneId)
        userReports.activeTab = tab.status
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
      const bottom = document.documentElement.scrollHeight - window.innerHeight
      if (bottom > 0 && window.scrollY / bottom >= 0.7 && !userReports.loadFailed) {
        userReports.fetchMore()
      }
      scrollTicking = false
    })
  })
})

class UserReports {
  constructor(baseUrl, errorMessage, contentTypeLabels, statusLabels, texts) {
    this.activeTab = 'all'
    this.baseUrl = baseUrl
    this.errorMessage = errorMessage
    this.contentTypeLabels = contentTypeLabels
    this.statusLabels = statusLabels
    this.texts = texts

    this.cursor = null
    this.hasMore = true
    this.fetching = false
    this.loadFailed = false
    this.showMore = document.getElementById('reports-show-more')
    this.showMore.addEventListener('click', () => this.fetchMore())

    this.containers = {}
    for (const tab of TAB_CONFIG) {
      this.containers[tab.status] = document.getElementById(tab.paneId)
    }
  }

  fetchMore() {
    if (!this.hasMore || this.fetching) return
    this.fetching = true
    this.showMore.disabled = true

    const params = new URLSearchParams({ limit: 20 })
    if (this.cursor) params.set('cursor', this.cursor)

    new ApiFetch(`${this.baseUrl}/api/users/me/reports?${params}`, 'GET', undefined, 'json')
      .run()
      .then((data) => {
        this._removeSkeletons()
        data.data.forEach((report) => {
          this._renderCard(report, this.containers.all)
          const filtered = this.containers[report.status]
          if (filtered) this._renderCard(report, filtered)
        })
        this.cursor = data.next_cursor
        this.hasMore = data.has_more
        // All tabs share one cursor. A later page may contain a tab's first match.
        if (!this.hasMore) {
          for (const container of Object.values(this.containers)) {
            if (!container.querySelector('.report-item')) {
              container.querySelector('.no-reports').classList.remove('d-none')
            }
          }
        }
        this.loadFailed = false
      })
      .catch((error) => {
        this.loadFailed = true
        this._removeSkeletons()
        this._handleError(error)
      })
      .finally(() => {
        this.fetching = false
        this.showMore.disabled = false
        this.showMore.hidden = !this.hasMore
      })
  }

  _renderCard(report, container) {
    const contentType = report.content_type || ''
    const contentTypeIcon = CONTENT_TYPE_ICONS[contentType] || 'flag'
    const reportTitle = this.contentTypeLabels[contentType] || contentType
    const category = this._categoryLabel(report.category || '')
    const status = report.status || 'pending'
    const statusLabel = escapeHtml(this.statusLabels[status] || status)
    const createdAt = this._formatDate(report.created_at)
    const resolvedHtml = report.resolved_at
      ? `<div class="report-resolved">${escapeHtml(this.texts.resolved.replace('%date%', () => this._formatDate(report.resolved_at)))}</div>`
      : ''

    container.insertAdjacentHTML(
      'beforeend',
      `<div id="${container.id}-${escapeAttr(String(report.id))}" class="report-item">
        <div class="report-card">
          <div class="report-icon">
            <span class="material-icons">${escapeHtml(contentTypeIcon)}</span>
          </div>
          <div class="report-content">
            <div class="report-title">${escapeHtml(reportTitle)}</div>
            <div class="report-category">${escapeHtml(this.texts.category.replace('%category%', () => category))}</div>
            <div class="report-date">${escapeHtml(createdAt)}</div>
            ${resolvedHtml}
          </div>
          <div class="report-status">
            <span class="report-badge report-badge-${escapeAttr(status)}">${statusLabel}</span>
          </div>
        </div>
      </div>`,
    )
  }

  // Unknown categories (e.g. added by the API later) fall back to the raw value.
  _categoryLabel(category) {
    return this.texts.categories[`category_${category}`] || category
  }

  _formatDate(dateString) {
    if (!dateString) return ''
    try {
      return new Intl.DateTimeFormat(getPageLocales(), {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
      }).format(new Date(dateString))
    } catch {
      return dateString
    }
  }

  _removeSkeletons() {
    for (const tab of TAB_CONFIG) {
      this.containers[tab.status]?.querySelectorAll('.js-skeleton').forEach((el) => {
        el.remove()
      })
    }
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

  selectChip(elementId, paneId) {
    const chip = document.getElementById(elementId)
    chip.selected = true
    chip.setAttribute('aria-selected', 'true')
    chip.classList.replace('chip-default', 'chip-selected')
    document.getElementById(paneId).classList.add('show', 'active')
  }

  _handleError(error) {
    const status =
      error?.status || (error?.message && parseInt(error.message.match(/\d+/)?.[0], 10))
    if (status === 401) {
      window.location.href = `${document.getElementById('js-api-routing').dataset.index}login`
      return
    }
    showSnackbar('#share-snackbar', this.errorMessage)
  }
}
