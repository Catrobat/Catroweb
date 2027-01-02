import { Controller } from '@hotwired/stimulus'
import { escapeHtml } from '../../Components/HtmlEscape'
import { getPageLocales } from '../../Components/PageLocale'
import { SnackbarDuration, showSnackbar } from '../../Layout/Snackbar'
import { studioPageUrl } from '../../Studio/StudioPageUrl.js'

/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static targets = ['loadMore']

  static values = {
    activitiesUrl: String,
    listElementId: String,
  }

  cursor = null
  loadFailed = false
  generation = 0

  /**
   * Initializing the activity list of a studio
   *
   * data-action="click->studio--activity-list#loadActivities"
   *
   * @returns {Promise<void>}
   */
  async loadActivities() {
    const listElement = document.getElementById(this.listElementIdValue)
    const generation = ++this.generation
    listElement.innerHTML = ''
    this.cursor = null
    this.loadFailed = false
    this.loadMoreTarget.disabled = false
    this.updateLoadMore()

    await this._fetchActivities(listElement, generation)
  }

  async loadMoreActivities() {
    const button = this.loadMoreTarget
    if (button.disabled || (!this.cursor && !this.loadFailed)) return

    const generation = this.generation
    const listElement = document.getElementById(this.listElementIdValue)
    button.disabled = true
    try {
      await this._fetchActivities(listElement, generation)
    } finally {
      if (generation === this.generation) button.disabled = false
    }
  }

  updateLoadMore() {
    const button = this.loadMoreTarget
    button.hidden = !this.cursor && !this.loadFailed
    button.textContent = this.loadFailed
      ? this.element.dataset.transTryAgain || 'Try again'
      : this.element.dataset.transLoadMore || 'Load more'
  }

  async _fetchActivities(listElement, generation) {
    const url = new URL(this.activitiesUrlValue, window.location.origin)
    url.searchParams.set('limit', '50')
    if (this.cursor) {
      url.searchParams.set('cursor', this.cursor)
    }

    try {
      const response = await fetch(url, { credentials: 'same-origin' })
      if (generation !== this.generation) return
      if (!response.ok) throw new Error(`HTTP ${response.status}`)

      const data = await response.json()
      if (generation !== this.generation) {
        return
      }
      const transJoin = this.element.dataset.transJoinStudio || '%user% joined the studio'
      const transAddProject = this.element.dataset.transAddProject || '%user% added a project'
      const transAddComment = this.element.dataset.transAddComment || '%user% added a comment'

      if (data.data && data.data.length > 0) {
        data.data.forEach((activity) => {
          const li = document.createElement('li')
          li.className = 'activity__list-entry'

          const date = activity.created_at
            ? new Date(activity.created_at).toLocaleDateString(getPageLocales(), {
                day: '2-digit',
                month: '2-digit',
                year: '2-digit',
              })
            : ''

          const userLink =
            '<a href="' +
            studioPageUrl(`/user/${encodeURIComponent(activity.user_id)}`) +
            '">' +
            escapeHtml(activity.username) +
            '</a>'

          let text = ''
          if (activity.type === 'user') {
            text = transJoin.replace('%user%', () => userLink)
          } else if (activity.type === 'project') {
            text = transAddProject.replace('%user%', () => userLink)
          } else if (activity.type === 'comment') {
            text = transAddComment.replace('%user%', () => userLink)
          }

          li.innerHTML =
            '<span class="activity__list-entry__date">' +
            escapeHtml(date) +
            ':&nbsp;</span><span>' +
            text +
            '</span>'

          listElement.appendChild(li)
        })
      }
      this.cursor = data.has_more ? data.next_cursor : null
      this.loadFailed = false
      this.updateLoadMore()
    } catch (e) {
      if (generation === this.generation) {
        this.loadFailed = true
        this.updateLoadMore()
        console.error('Failed to load activities:', e)
        showSnackbar('#share-snackbar', this.element.dataset.transError, SnackbarDuration.error)
      }
    }
  }
}
