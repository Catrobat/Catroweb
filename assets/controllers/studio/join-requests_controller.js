import { Controller } from '@hotwired/stimulus'
import { escapeAttr, escapeHtml } from '../../Components/HtmlEscape'
import { buildPictureHTML } from '../../Layout/ImageVariants'
import { SnackbarDuration, showSnackbar } from '../../Layout/Snackbar'
import { handleStudio403 } from '../../Studio/AccountStateRefusal.js'
import { studioPageUrl } from '../../Studio/StudioPageUrl.js'

/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static targets = ['loadMore']

  static values = {
    joinRequestsUrl: String,
    studioId: String,
    listElementId: String,
  }

  cursor = null
  pendingActions = new Set()
  resolvedDuringListLoad = null

  /**
   * Load pending join requests for the studio
   *
   * data-action="click->studio--join-requests#loadJoinRequests"
   */
  async loadJoinRequests() {
    const listElement = document.getElementById(this.listElementIdValue)
    listElement.innerHTML = ''
    this.cursor = null
    this.requestsGeneration = (this.requestsGeneration ?? 0) + 1
    if (this.hasLoadMoreTarget) {
      this.loadMoreTarget.hidden = true
      this.loadMoreTarget.disabled = false
    }

    await this._fetchJoinRequests(listElement)
  }

  async loadMoreJoinRequests() {
    if (!this.cursor) return
    const button = this.loadMoreTarget
    if (button.disabled) return
    button.disabled = true
    const generation = this.requestsGeneration
    const listElement = document.getElementById(this.listElementIdValue)
    try {
      await this._fetchJoinRequests(listElement)
    } finally {
      if (generation === this.requestsGeneration) {
        button.disabled = false
      }
    }
  }

  async _fetchJoinRequests(listElement) {
    const generation = this.requestsGeneration
    const url = new URL(this.joinRequestsUrlValue, window.location.origin)
    url.searchParams.set('limit', '50')
    if (this.cursor) {
      url.searchParams.set('cursor', this.cursor)
    }

    const resolvedDuringLoad = new Set()
    this.resolvedDuringListLoad = resolvedDuringLoad
    try {
      const response = await fetch(url, {
        credentials: 'same-origin',
      })
      if (generation !== this.requestsGeneration) {
        return
      }
      if (!response.ok) {
        showSnackbar(
          '#share-snackbar',
          this.element.dataset.transError || 'Something went wrong. Please try again.',
          SnackbarDuration.error,
        )
        return
      }

      const data = await response.json()
      if (generation !== this.requestsGeneration) {
        return
      }

      this.cursor = data.has_more && data.next_cursor ? data.next_cursor : null
      if (this.hasLoadMoreTarget) {
        this.loadMoreTarget.hidden = !this.cursor
      }

      const pendingRequests = (data.data ?? []).filter(({ id }) => !resolvedDuringLoad.has(id))
      if (pendingRequests.length > 0) {
        listElement.querySelectorAll('.join-request-empty').forEach((el) => {
          el.remove()
        })
        pendingRequests.forEach((request) => {
          listElement.appendChild(this._renderJoinRequest(request))
        })
      }
      this._syncEmptyState(listElement)
    } catch (e) {
      if (generation !== this.requestsGeneration) {
        return
      }
      console.error('Failed to load join requests:', e)
      showSnackbar(
        '#share-snackbar',
        this.element.dataset.transError || 'Something went wrong. Please try again.',
        SnackbarDuration.error,
      )
    } finally {
      if (this.resolvedDuringListLoad === resolvedDuringLoad) {
        this.resolvedDuringListLoad = null
      }
    }
  }

  _syncEmptyState(listElement) {
    if (listElement.children.length === 0 && !this.cursor) {
      const emptyItem = document.createElement('li')
      emptyItem.className = 'join-request-empty text-muted text-center py-4'
      emptyItem.textContent = this.element.dataset.transNoRequests || 'No pending join requests.'
      listElement.appendChild(emptyItem)
    }
  }

  _renderJoinRequest(request) {
    const li = document.createElement('li')
    li.className = 'member__list-entry'
    li.id = `join-request-${request.id}`

    const username = escapeHtml(request.username || 'Unknown')
    const profileUrl = escapeAttr(studioPageUrl(`/user/${request.user_id}`))
    const transAccept = escapeHtml(this.element.dataset.transAccept || 'Accept')
    const transDecline = escapeHtml(this.element.dataset.transDecline || 'Decline')

    li.innerHTML = `
      <a href="${profileUrl}">
        ${buildPictureHTML(request.avatar, 'thumb', '/images/default/avatar_default-thumb@1x.webp', 'class="member__list-entry__image" alt=""')}
      </a>
      <div class="ps-3 flex-grow-1">
        <a href="${profileUrl}" class="fw-medium text-decoration-none">${username}</a>
      </div>
      <div class="d-flex gap-2 ms-auto">
        <button class="btn btn-sm btn-success join-request-accept-btn"
                data-request-id="${request.id}">
          <span class="material-icons" style="font-size: 18px; vertical-align: middle;">check</span>
          ${transAccept}
        </button>
        <button class="btn btn-sm btn-outline-danger join-request-decline-btn"
                data-request-id="${request.id}">
          <span class="material-icons" style="font-size: 18px; vertical-align: middle;">close</span>
          ${transDecline}
        </button>
      </div>
    `

    this._setActionButtonsDisabled(li, this.pendingActions.has(request.id))
    li.querySelector('.join-request-accept-btn').addEventListener('click', () => {
      this._handleAction(request.id, 'accept')
    })

    li.querySelector('.join-request-decline-btn').addEventListener('click', () => {
      this._handleAction(request.id, 'decline')
    })

    return li
  }

  _setActionButtonsDisabled(item, disabled) {
    item
      ?.querySelectorAll('.join-request-accept-btn, .join-request-decline-btn')
      .forEach((button) => {
        button.disabled = disabled
      })
  }

  async _handleAction(requestId, action) {
    if (this.pendingActions.has(requestId)) return
    this.pendingActions.add(requestId)
    const itemId = `join-request-${requestId}`
    this._setActionButtonsDisabled(document.getElementById(itemId), true)

    const baseUrl = this.joinRequestsUrlValue
    const url = `${baseUrl}/${requestId}/${action}`

    try {
      const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
      })

      if (response.ok) {
        this.resolvedDuringListLoad?.add(requestId)
        const item = document.getElementById(itemId)
        if (item) {
          item.remove()
        }

        if (action === 'accept') {
          document.querySelectorAll('.member_count').forEach((el) => {
            el.textContent = String((parseInt(el.textContent, 10) || 0) + 1)
          })
        }

        // Update the badge count
        const badge = document.getElementById('join-requests-badge')
        if (badge) {
          const currentCount = parseInt(badge.textContent, 10) || 0
          const newCount = Math.max(0, currentCount - 1)
          badge.textContent = newCount.toString()
          if (newCount === 0) {
            badge.style.display = 'none'
          }
        }

        // An in-flight list load will update the empty state when it has rendered.
        const listElement = document.getElementById(this.listElementIdValue)
        if (listElement && !this.resolvedDuringListLoad) {
          this._syncEmptyState(listElement)
        }

        const msgKey = action === 'accept' ? 'transAcceptSuccess' : 'transDeclineSuccess'
        const defaultMsg = action === 'accept' ? 'Join request accepted.' : 'Join request declined.'
        showSnackbar(
          '#share-snackbar',
          this.element.dataset[msgKey] || defaultMsg,
          SnackbarDuration.short,
        )
      } else if (response.status === 403) {
        await handleStudio403(
          response,
          this.element.dataset.transError || 'Something went wrong. Please try again.',
        )
      } else {
        showSnackbar(
          '#share-snackbar',
          this.element.dataset.transError || 'Something went wrong. Please try again.',
          SnackbarDuration.error,
        )
      }
    } catch (e) {
      console.error(`Failed to ${action} join request:`, e)
      showSnackbar(
        '#share-snackbar',
        this.element.dataset.transError || 'Something went wrong. Please try again.',
        SnackbarDuration.error,
      )
    } finally {
      this.pendingActions.delete(requestId)
      this._setActionButtonsDisabled(document.getElementById(itemId), false)
    }
  }
}
