import { Controller } from '@hotwired/stimulus'
import { getPageLocales } from '../../Components/PageLocale'
import { withDisabledButton } from '../../Components/PendingButton'
import { createPictureElement } from '../../Layout/ImageVariants'
import { SnackbarDuration, showSnackbar } from '../../Layout/Snackbar'
import { handleAccountState403 } from '../../Security/AccountStateErrorHandler'

const PENDING_KEY = 'pendingDocComment'
const PAGE_SIZE = 10

// Comments and tips on a docs page (templates/Docs/Comments.html.twig), through /api/docs/pages/{path}/comments.
// Replies, reporting and deleting use the generic /api/comments/{id}/… endpoints, as on projects.
export default class extends Controller {
  static values = {
    docPath: String,
    listUrl: String,
    commentsUrl: String,
    loginUrl: String,
    isLoggedIn: Boolean,
    isAdmin: Boolean,
    currentUserId: String,
    profileUrl: String,
    defaultAvatarUrl: String,
  }

  static targets = ['form', 'input', 'cancel', 'empty', 'list', 'more']

  cursor = null
  parentId = null
  loading = false

  connect() {
    this.restorePending()
    this.load()
  }

  async load() {
    if (this.loading) return
    this.loading = true
    if (this.hasMoreTarget) this.moreTarget.disabled = true

    try {
      const data = await this.fetchPage(this.listUrlValue, this.cursor)
      if (!data) return
      for (const comment of data.data) {
        if (!this.listTarget.querySelector(`#comment-${CSS.escape(comment.id)}`)) {
          this.listTarget.append(this.render(comment))
        }
      }
      this.cursor = data.next_cursor
      this.moreTarget.hidden = !data.has_more
      this.emptyTarget.hidden = this.listTarget.childElementCount > 0
    } finally {
      this.loading = false
      if (this.hasMoreTarget) this.moreTarget.disabled = false
    }
  }

  async fetchPage(url, cursor) {
    const query = new URLSearchParams({ limit: String(PAGE_SIZE) })
    if (cursor) query.set('cursor', cursor)
    try {
      const response = await fetch(`${url}?${query}`, { credentials: 'same-origin' })
      if (response.ok) return await response.json()
    } catch {
      // fall through to the error message
    }
    this.snack(this.element.dataset.transError)
    return null
  }

  render(comment) {
    const own = this.currentUserIdValue !== '' && comment.user?.id === this.currentUserIdValue
    const el = document.createElement('article')
    el.className = comment.parent_id ? 'single-reply' : 'single-comment'
    el.id = `comment-${comment.id}`
    el.dataset.commentId = comment.id
    el.dataset.createdAt = comment.created_at

    const profile = this.profileUrlValue.replace(
      '__USER_ID__',
      encodeURIComponent(comment.user?.id || ''),
    )
    const avatar = document.createElement('a')
    avatar.className = 'comment-avatar'
    avatar.href = profile
    avatar.append(
      createPictureElement(comment.user?.avatar || null, 'thumb', this.defaultAvatarUrlValue, {
        class: 'comment-avatar-img',
        alt: '',
        width: 40,
        height: 40,
      }),
    )

    const body = document.createElement('div')
    body.className = 'comment-payload-wrapper'
    const header = document.createElement('div')
    header.className = 'comment-header'
    const name = document.createElement('a')
    name.className = 'usr-name'
    name.href = profile
    name.textContent = comment.user?.username || ''
    const date = document.createElement('span')
    date.className = 'comment-meta'
    date.textContent = new Date(comment.created_at).toLocaleString(getPageLocales())
    const actions = document.createElement('div')
    actions.className = 'comment-actions'
    header.append(name, date, actions)

    const text = document.createElement('p')
    text.className = 'comment-text'
    if (comment.is_deleted) {
      text.classList.add('deleted-comment')
      text.textContent = this.element.dataset.transDeleted
    } else {
      text.textContent = comment.message || ''
    }
    body.append(header, text)

    if (!comment.parent_id && !comment.is_deleted) {
      actions.append(this.button('reply', 'reply', this.element.dataset.transReply))
    }
    if (!comment.is_deleted && !own && !comment.user?.approved) {
      actions.append(this.button('report', 'report', this.element.dataset.transReport))
    }
    if (!comment.is_deleted && (own || this.isAdminValue)) {
      actions.append(this.button('delete', 'delete', this.element.dataset.transDelete))
    }
    if (!comment.parent_id) {
      const replies = document.createElement('div')
      replies.className = 'docs-comments__replies'
      if (comment.reply_count > 0) {
        const toggle = this.button('replies', 'forum', '')
        toggle.dataset.replyCount = comment.reply_count
        const label = document.createElement('span')
        label.className = 'docs-comments__replies-label'
        label.textContent = this.replyCountLabel(comment.reply_count)
        toggle.append(label)
        replies.append(toggle)
      }
      body.append(replies)
    }

    el.append(avatar, body)
    return el
  }

  button(action, icon, label) {
    const button = document.createElement('button')
    button.type = 'button'
    button.className = `comment-${action}-button catro-icon-button`
    button.dataset.commentAction = action
    if (label) {
      button.title = label
      button.setAttribute('aria-label', label)
    }
    const i = document.createElement('i')
    i.className = 'material-icons'
    i.setAttribute('aria-hidden', 'true')
    i.textContent = icon
    button.append(i)
    return button
  }

  act(event) {
    const button = event.target.closest('[data-comment-action]')
    const comment = button?.closest('[data-comment-id]')
    if (!comment) return
    const id = comment.dataset.commentId
    const action = button.dataset.commentAction
    if (action === 'reply') this.startReply(id)
    else if (action === 'replies') this.showReplies(comment, button)
    else if (action === 'report') this.report(id)
    else if (action === 'delete') this.confirmDelete(id, comment)
  }

  startReply(id) {
    this.parentId = id
    this.cancelTarget.hidden = false
    document.getElementById(`comment-${id}`)?.after(this.formTarget)
    this.inputTarget.focus()
  }

  cancelReply() {
    this.parentId = null
    this.cancelTarget.hidden = true
    this.element.querySelector('.docs-comments__title').after(this.formTarget)
  }

  showReplies(comment, toggle) {
    return withDisabledButton(toggle, async () => {
      const container = comment.querySelector('.docs-comments__replies')
      const url = `${this.commentsUrlValue}/${comment.dataset.commentId}/replies`
      const label = toggle.querySelector('.docs-comments__replies-label')
      label.textContent = this.element.dataset.transLoadingReplies
      toggle.setAttribute('aria-busy', 'true')
      let cursor = toggle.dataset.nextCursor || null
      try {
        do {
          const data = await this.fetchPage(url, cursor)
          if (!data) return
          for (const reply of data.data) {
            this.insertReply(container, reply)
          }
          cursor = data.has_more ? data.next_cursor : null
          toggle.dataset.nextCursor = cursor ?? ''
        } while (cursor)
        toggle.remove()
      } finally {
        // A reply posted while loading changed the count.
        label.textContent = this.replyCountLabel(toggle.dataset.replyCount)
        toggle.removeAttribute('aria-busy')
      }
    })
  }

  replyCountLabel(count) {
    return this.element.dataset.transShowReplies.replace('%count%', String(count))
  }

  // Replies read oldest first, the API's order (date, then id) reversed. Pages and a reply posted
  // meanwhile can arrive in any order, so each reply goes into its place, once.
  insertReply(container, reply) {
    const shown = [...container.children].filter((el) => el.dataset.createdAt)
    if (shown.some((el) => el.dataset.commentId === reply.id)) return
    const date = Date.parse(reply.created_at)
    const next = shown.find((el) => {
      const shownDate = Date.parse(el.dataset.createdAt)
      return shownDate > date || (shownDate === date && el.dataset.commentId > reply.id)
    })
    container.insertBefore(this.render(reply), next ?? null)
  }

  post(event) {
    event.preventDefault()
    const button = this.formTarget.querySelector('[type="submit"]')
    return withDisabledButton(button, () => this.sendComment())
  }

  async sendComment() {
    const draft = this.inputTarget.value
    const message = draft.trim()
    if (message === '') return
    const payload = { message, parent_id: this.parentId }

    if (!this.isLoggedInValue) {
      sessionStorage.setItem(
        PENDING_KEY,
        JSON.stringify({ docPath: this.docPathValue, ...payload }),
      )
      window.location.href = this.loginUrlValue
      return
    }

    let response
    try {
      response = await fetch(this.listUrlValue, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      })
    } catch {
      this.snack(this.element.dataset.transError)
      return
    }

    if (response.status === 201) {
      const comment = await response.json()
      if (comment.parent_id) {
        const replies = document.querySelector(
          `#comment-${CSS.escape(comment.parent_id)} .docs-comments__replies`,
        )
        // Replies not opened yet: count the new one too.
        const toggle = replies?.querySelector('[data-comment-action="replies"]')
        if (toggle) {
          toggle.dataset.replyCount = Number(toggle.dataset.replyCount) + 1
          // While loading, the label stays "Loading replies…"; it is rebuilt when loading ends.
          if (!toggle.hasAttribute('aria-busy')) {
            toggle.querySelector('.docs-comments__replies-label').textContent =
              this.replyCountLabel(toggle.dataset.replyCount)
          }
        }
        if (replies) this.insertReply(replies, comment)
      } else {
        if (!this.listTarget.querySelector(`#comment-${CSS.escape(comment.id)}`)) {
          this.listTarget.prepend(this.render(comment))
        }
      }
      this.emptyTarget.hidden = true
      if (this.inputTarget.value === draft) {
        this.inputTarget.value = ''
        if (this.parentId && this.parentId === payload.parent_id) this.cancelReply()
      }
    } else if (response.status === 401) {
      window.location.href = this.loginUrlValue
    } else if (response.status === 403) {
      handleAccountState403(
        response,
        {
          unverified: this.element.dataset.transUnverified,
          suspended: this.element.dataset.transSuspended,
          error: this.element.dataset.transError,
        },
        this.element.dataset.transError,
      )
    } else if (response.status === 429) {
      this.snack(this.element.dataset.transRateLimited)
    } else {
      this.snack(this.element.dataset.transError)
    }
  }

  // A guest's comment survives the login, for this page only.
  restorePending() {
    const raw = sessionStorage.getItem(PENDING_KEY)
    if (!raw || !this.isLoggedInValue) return
    sessionStorage.removeItem(PENDING_KEY)
    try {
      const pending = JSON.parse(raw)
      if (pending.docPath !== this.docPathValue || typeof pending.message !== 'string') return
      this.inputTarget.value = pending.message
      if (pending.parent_id) {
        this.parentId = String(pending.parent_id)
        this.cancelTarget.hidden = false
      }
      this.element.scrollIntoView()
    } catch {
      // ignore a broken entry
    }
  }

  report(id) {
    const data = this.element.dataset
    import('../../Moderation/ReportDialog').then(({ showReportDialog, reportDialogTexts }) =>
      showReportDialog({
        contentType: 'comment',
        contentId: id,
        apiUrl: `${this.commentsUrlValue}/${encodeURIComponent(id)}/report`,
        loginUrl: this.loginUrlValue,
        isLoggedIn: this.isLoggedInValue,
        translations: {
          title: data.transReportTitle,
          submit: data.transReportSubmit,
          cancel: data.transCancel,
          success: data.transReportSuccess,
          error: data.transReportError,
          duplicate: data.transReportDuplicate,
          trustTooLow: data.transReportTrustTooLow,
          unverified: data.transReportUnverified,
          suspended: data.transSuspended,
          rateLimited: data.transReportRateLimited,
          notePlaceholder: data.transReportPlaceholder,
          ...reportDialogTexts(data),
        },
      }),
    )
  }

  async confirmDelete(id, comment) {
    const data = this.element.dataset
    const { default: Swal } = await import('sweetalert2')
    const result = await Swal.fire({
      title: data.transAreYouSure,
      text: data.transDeleteConfirmation,
      icon: 'warning',
      showCancelButton: true,
      customClass: { confirmButton: 'btn btn-primary', cancelButton: 'btn btn-outline-primary' },
      buttonsStyling: false,
      confirmButtonText: data.transDeleteIt,
      cancelButtonText: data.transCancel,
    })
    if (!result.isConfirmed) return
    await this.deleteComment(id, comment)
  }

  async deleteComment(id, comment) {
    this.deleting ??= new Set()
    if (this.deleting.has(id)) return
    this.deleting.add(id)

    try {
      const response = await fetch(`${this.commentsUrlValue}/${encodeURIComponent(id)}`, {
        method: 'DELETE',
        credentials: 'same-origin',
      }).catch(() => null)
      if (response?.status === 403) {
        await handleAccountState403(
          response,
          {
            unverified: this.element.dataset.transUnverified,
            suspended: this.element.dataset.transSuspended,
          },
          this.element.dataset.transError,
        )
        return
      }
      if (!response?.ok) {
        this.snack(this.element.dataset.transError)
        return
      }
      const text = comment.querySelector('.comment-text')
      text.classList.add('deleted-comment')
      text.textContent = this.element.dataset.transDeleted
      comment
        .querySelectorAll(
          ':scope > .comment-payload-wrapper > .comment-header [data-comment-action]',
        )
        .forEach((button) => {
          button.remove()
        })
      if (this.parentId === id) this.cancelReply()
    } finally {
      this.deleting.delete(id)
    }
  }

  snack(message) {
    showSnackbar('#share-snackbar', message, SnackbarDuration.error)
  }
}
