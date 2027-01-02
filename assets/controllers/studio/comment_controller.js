import { Controller } from '@hotwired/stimulus'
import AcceptLanguage from '../../Api/AcceptLanguage'
import { extractFieldErrors } from '../../Api/ResponseHelper'
import { escapeAttr, escapeHtml } from '../../Components/HtmlEscape'
import { getPageLocales } from '../../Components/PageLocale'
import { withDisabledButton } from '../../Components/PendingButton'
import { buildPictureHTML } from '../../Layout/ImageVariants'
import { SnackbarDuration, showSnackbar } from '../../Layout/Snackbar'
import { handleStudio403 } from '../../Studio/AccountStateRefusal.js'
import { studioPageUrl } from '../../Studio/StudioPageUrl.js'

/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static values = {
    commentsUrl: String,
    postUrl: String,
    deleteUrl: String,
    userRole: String,
    userName: String,
    isLoggedIn: Boolean,
    commentsEnabled: Boolean,
  }

  static targets = [
    'container',
    'loadMore',
    'noComments',
    'disabledComments',
    'form',
    'messageInput',
    'commentButtons',
  ]

  cursor = null
  hasMore = false
  loading = false
  countVersion = 0

  connect() {
    if (!this.commentsEnabledValue) {
      if (this.hasDisabledCommentsTarget) {
        this.disabledCommentsTarget.style.display = 'block'
      }
      if (this.hasFormTarget) {
        this.formTarget.style.display = 'none'
      }
      return
    }
    this.loadComments()
  }

  async loadComments() {
    if (this.loading) {
      return
    }

    this.loading = true
    const loadMoreButton = this.hasLoadMoreTarget
      ? this.loadMoreTarget.querySelector('button')
      : null
    if (loadMoreButton) {
      loadMoreButton.disabled = true
    }

    const url = new URL(this.commentsUrlValue, window.location.origin)
    url.searchParams.set('limit', '20')
    if (this.cursor) {
      url.searchParams.set('cursor', this.cursor)
    }

    try {
      const response = await fetch(url, { credentials: 'same-origin' })
      if (!response.ok) {
        throw new Error(`HTTP ${response.status}`)
      }

      const data = await response.json()
      this.hasMore = data.has_more
      this.cursor = data.next_cursor

      if (data.data && data.data.length > 0) {
        if (this.hasNoCommentsTarget) {
          this.noCommentsTarget.style.display = 'none'
        }
        data.data.forEach((comment) => {
          this.renderComment(comment)
        })
      } else if (!this.cursor) {
        if (this.hasNoCommentsTarget) {
          this.noCommentsTarget.style.display = 'block'
        }
      }

      if (this.hasLoadMoreTarget) {
        this.loadMoreTarget.style.display = this.hasMore ? 'block' : 'none'
      }
    } catch (e) {
      console.error('Failed to load comments:', e)
      showSnackbar(
        '#share-snackbar',
        this.element.dataset.transLoadError || 'Something went wrong. Please try again.',
        SnackbarDuration.error,
      )
    } finally {
      this.loading = false
      if (loadMoreButton) {
        loadMoreButton.disabled = false
      }
    }
  }

  renderComment(comment, { prepend = false } = {}) {
    const canDelete =
      this.userRoleValue === 'admin' ||
      (this.isLoggedInValue && comment.username === this.userNameValue)

    const rawDate = comment.created_at || comment.timestamp
    const dateStr = rawDate ? new Date(rawDate).toLocaleString(getPageLocales()) : ''

    const isOwnComment = this.isLoggedInValue && comment.username === this.userNameValue
    const showReport = !isOwnComment && !comment.is_deleted && !comment.user_approved

    const reportBtn = showReport
      ? `<button type="button" id="comment-report-button-${escapeAttr(String(comment.id))}"
            class="comment-report-button"
            data-action="click->studio--comment#reportComment"
            data-comment-id="${escapeAttr(String(comment.id))}"
            data-bs-toggle="tooltip"
            aria-label="${escapeAttr(this.element.dataset.transReport || 'Report')}"
            title="${escapeAttr(this.element.dataset.transReport || 'Report')}">
          <i class="material-icons" aria-hidden="true">report</i>
        </button>`
      : ''

    const deleteBtn = canDelete
      ? `<button type="button" class="comment-delete-button"
            data-action="click->studio--comment#confirmDeleteComment"
            data-comment-id="${escapeAttr(String(comment.id))}"
            data-bs-toggle="tooltip"
            aria-label="${escapeAttr(this.element.dataset.transRemoveComment || 'Remove comment')}"
            title="${escapeAttr(this.element.dataset.transRemoveComment || 'Remove comment')}">
          <i class="material-icons text-danger" aria-hidden="true">delete</i>
        </button>`
      : ''

    const replyInfo =
      comment.reply_count > 0
        ? `<div class="comment-replies-count">
            <i class="material-icons">comment</i>
            <span>${comment.reply_count} ${escapeHtml(this.element.dataset.transReplies || 'replies')}</span>
          </div>`
        : ''

    const el = document.createElement('div')
    el.id = `comment-${comment.id}`
    el.className = 'single-comment'
    el.dataset.commentId = comment.id
    if (comment.parent_id) {
      el.dataset.parentId = comment.parent_id
    }
    el.innerHTML = `
      <div class="comment-avatar">
        <a href="${escapeAttr(studioPageUrl(`/user/${comment.user_id || ''}`))}">
          ${buildPictureHTML(comment.user_avatar, 'thumb', '/images/default/avatar_default-thumb@1x.webp', 'class="comment-avatar-img" alt="Avatar" width="48" height="48"')}
        </a>
      </div>
      <div class="comment-payload-wrapper">
        <div class="comment-header">
          <div class="comment-user-info">
            <a href="${escapeAttr(studioPageUrl(`/user/${comment.user_id || ''}`))}" class="usr-name no-overflow">
              <span>${escapeHtml(comment.username || '')}</span>
            </a>
            <div class="comment-meta">
              <i class="material-icons">access_time_filled</i>
              <span class="comment-upload-date">${escapeHtml(dateStr)}</span>
            </div>
          </div>
          <div class="comment-actions d-flex align-items-center gap-2">
            ${replyInfo}
            ${reportBtn}
            ${deleteBtn}
          </div>
        </div>
        <div class="comment-text">
          <p>${escapeHtml(comment.message || '')}</p>
        </div>
      </div>
    `

    if (prepend) {
      this.containerTarget.prepend(el)
    } else {
      this.containerTarget.appendChild(el)
    }
  }

  loadMore() {
    if (this.hasMore) {
      this.loadComments()
    }
  }

  cancelComment() {
    if (this.hasMessageInputTarget) {
      this.messageInputTarget.value = ''
      this.messageInputTarget.style.height = '40px'
    }
    if (this.hasCommentButtonsTarget) {
      this.commentButtonsTarget.style.display = 'none'
    }
  }

  onMessageFocus() {
    if (this.hasCommentButtonsTarget) {
      this.commentButtonsTarget.style.display = 'flex'
    }
    if (this.hasMessageInputTarget) {
      this.messageInputTarget.style.height = '100px'
    }
  }

  postComment(event) {
    event.preventDefault()
    return withDisabledButton(event.currentTarget, () => this.sendComment())
  }

  async sendComment() {
    if (!this.hasMessageInputTarget) {
      return
    }

    const submittedText = this.messageInputTarget.value
    const message = submittedText.trim()
    if (message === '') {
      return
    }

    try {
      const response = await fetch(this.postUrlValue, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'Accept-Language': new AcceptLanguage().get(),
        },
        body: JSON.stringify({ message: message }),
      })

      if (response.status === 201) {
        const comment = await response.json()
        // The list is newest first
        this.renderComment(comment, { prepend: true })
        if (this.messageInputTarget.value === submittedText) this.cancelComment()
        if (this.hasNoCommentsTarget) {
          this.noCommentsTarget.style.display = 'none'
        }
        this.updateCount(1)
      } else if (response.status === 403) {
        await handleStudio403(
          response,
          this.element.dataset.transPostError || 'Failed to post comment.',
        )
      } else if (response.status === 429) {
        showSnackbar(
          '#share-snackbar',
          this.element.dataset.transRateLimited ||
            "You're posting comments too quickly. Please wait a moment.",
          SnackbarDuration.error,
        )
      } else if (response.status === 422) {
        const body = await response.json().catch(() => null)
        const serverMessage = extractFieldErrors(body)?.message
        showSnackbar(
          '#share-snackbar',
          serverMessage || this.element.dataset.transPostError || 'Failed to post comment.',
          SnackbarDuration.error,
        )
      } else {
        showSnackbar(
          '#share-snackbar',
          this.element.dataset.transPostError || 'Failed to post comment.',
          SnackbarDuration.error,
        )
      }
    } catch (e) {
      console.error('Failed to post comment:', e)
      showSnackbar(
        '#share-snackbar',
        this.element.dataset.transPostError || 'Failed to post comment.',
        SnackbarDuration.error,
      )
    }
  }

  reportComment(event) {
    const commentId =
      event.currentTarget.dataset.commentId ||
      event.target.closest('[data-comment-id]')?.dataset.commentId

    if (!commentId) {
      return
    }

    const apiUrl = `/api/comments/${encodeURIComponent(commentId)}/report`

    import('../../Moderation/ReportDialog').then(({ showReportDialog, reportDialogTexts }) =>
      showReportDialog({
        contentType: 'comment',
        contentId: commentId,
        apiUrl,
        loginUrl: this.element.dataset.pathLoginUrl || '/app/login',
        isLoggedIn: this.isLoggedInValue,
        translations: {
          title: this.element.dataset.transReportTitle || 'Report',
          submit: this.element.dataset.transReportSubmit || 'Submit Report',
          cancel: this.element.dataset.transReportCancel || 'Cancel',
          success: this.element.dataset.transReportSuccess || 'Your report has been submitted.',
          error:
            this.element.dataset.transReportError || 'Oops, that did not work. Please try again!',
          duplicate:
            this.element.dataset.transReportDuplicate || "You've already reported this content.",
          trustTooLow:
            this.element.dataset.transReportTrustTooLow ||
            'Your account is too new to file reports.',
          unverified: this.element.dataset.transReportUnverified || 'Email verification required.',
          suspended:
            this.element.dataset.transReportSuspended || 'Your account has been suspended.',
          rateLimited:
            this.element.dataset.transReportRateLimited ||
            "You're submitting reports too quickly. Please wait and try again.",
          notePlaceholder:
            this.element.dataset.transReportPlaceholder ||
            'Please describe why you are reporting this...',
          ...reportDialogTexts(this.element.dataset),
        },
      }),
    )
  }

  async confirmDeleteComment(event) {
    const commentId =
      event.currentTarget.dataset.commentId ||
      event.target.closest('[data-comment-id]')?.dataset.commentId

    const { default: Swal } = await import('sweetalert2')
    const result = await Swal.fire({
      title: this.element.dataset.transAreYouSure || 'Are you sure?',
      text: this.element.dataset.transNoWayOfReturn || 'This cannot be undone.',
      icon: 'warning',
      showCancelButton: true,
      allowOutsideClick: false,
      customClass: {
        confirmButton: 'btn btn-primary',
        cancelButton: 'btn btn-outline-primary',
      },
      buttonsStyling: false,
      confirmButtonText: this.element.dataset.transDeleteIt || 'Delete',
      cancelButtonText: this.element.dataset.transCancel || 'Cancel',
    })

    if (result.isConfirmed) {
      await this.deleteComment(commentId)
    }
  }

  async deleteComment(commentId) {
    this._deletingComments ??= new Set()
    if (this._deletingComments.has(commentId)) {
      return
    }
    this._deletingComments.add(commentId)

    const url = this.deleteUrlValue.replace('__COMMENT_ID__', encodeURIComponent(commentId))
    try {
      const response = await fetch(url, {
        method: 'DELETE',
        credentials: 'same-origin',
      })
      if (response.ok) {
        const deletedText = this.element.dataset.transDeletedComment || 'Deleted'
        const commentEl = this.containerTarget.querySelector(`#comment-${CSS.escape(commentId)}`)
        if (commentEl) {
          const textWrapper = commentEl.querySelector('.comment-text')
          if (textWrapper) {
            textWrapper.innerHTML = `<p><span class="deleted-comment">${escapeHtml(deletedText)}</span></p>`
          }
          const actions = commentEl.querySelector('.comment-actions')
          if (actions) {
            Array.from(actions.children).forEach((child) => {
              if (!child.classList.contains('comment-replies-count')) {
                child.remove()
              }
            })
          }
          commentEl.classList.add('deleted-comment-wrapper')
        }
        // The server's comment count leaves replies out.
        if (!commentEl?.dataset.parentId) {
          this.updateCount(-1)
        }
      } else if (response.status === 403) {
        await handleStudio403(
          response,
          this.element.dataset.transRemoveError || 'Failed to remove comment.',
        )
      } else {
        showSnackbar(
          '#share-snackbar',
          this.element.dataset.transRemoveError || 'Failed to remove comment.',
          SnackbarDuration.error,
        )
      }
    } catch (e) {
      console.error('Failed to delete comment:', e)
      showSnackbar(
        '#share-snackbar',
        this.element.dataset.transRemoveError || 'Failed to remove comment.',
        SnackbarDuration.error,
      )
    } finally {
      this._deletingComments.delete(commentId)
    }
  }

  async updateCount(delta) {
    // The tab belongs to the header, outside this controller's comments-pane scope.
    const count = document.getElementById('comments-count')
    if (!count) {
      return
    }
    const version = ++this.countVersion
    const current = parseInt(count.textContent, 10)
    if (!Number.isNaN(current)) {
      count.textContent = String(Math.max(0, current + delta))
      return
    }

    // The header has not loaded, so there is no number to count from.
    try {
      const response = await fetch(this.commentsUrlValue.replace(/\/comments$/, ''), {
        credentials: 'same-origin',
      })
      if (response.ok) {
        const studio = await response.json()
        // A slow response must not overwrite a newer count.
        if (version === this.countVersion) {
          count.textContent = String(studio.comments_count ?? '')
        }
      }
    } catch (e) {
      console.error('Failed to load the comment count:', e)
    }
  }
}
