import { Controller } from '@hotwired/stimulus'
import '@material/web/iconbutton/icon-button.js'
import '@material/web/menu/menu-item.js'
import '@material/web/menu/menu.js'
import { escapeAttr, escapeHtml } from '../../Components/HtmlEscape'
import { withDisabledButton } from '../../Components/PendingButton'
import { buildPictureHTML } from '../../Layout/ImageVariants'
import { SnackbarDuration, showSnackbar } from '../../Layout/Snackbar'
import { handleStudio403 } from '../../Studio/AccountStateRefusal.js'
import { studioPageUrl } from '../../Studio/StudioPageUrl.js'

/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static targets = ['loadMore', 'bannedSection', 'bannedList', 'bannedLoadMore']

  static values = {
    membersUrl: String,
    studioId: String,
    listElementId: String,
  }

  /**
   * Initializing the members list of a studio
   *
   * data-action="click->studio--member-list#loadMembers"
   *
   * @returns {Promise<void>}
   */
  async loadMembers() {
    const listElement = document.getElementById(this.listElementIdValue)
    listElement.innerHTML = ''
    this.memberCursor = null
    this.membersGeneration = (this.membersGeneration ?? 0) + 1
    this.loadMoreTarget.hidden = true

    try {
      if (!(await this._fetchMembers())) {
        return
      }

      if (this.hasBannedListTarget) {
        this.bannedListTarget.innerHTML = ''
        this.bannedCursor = null
        await this.loadBannedMembers()
      }
    } catch (e) {
      console.error('Failed to load members:', e)
      showSnackbar(
        '#share-snackbar',
        this.element.dataset.transError || 'Failed to load members.',
        SnackbarDuration.error,
      )
    }
  }

  async loadMoreMembers() {
    const button = this.loadMoreTarget
    if (button.disabled) return
    button.disabled = true
    try {
      await this._fetchMembers()
    } catch (e) {
      console.error('Failed to load more members:', e)
      showSnackbar(
        '#share-snackbar',
        this.element.dataset.transError || 'Failed to load members.',
        SnackbarDuration.error,
      )
    } finally {
      button.disabled = false
    }
  }

  async _fetchMembers() {
    const generation = this.membersGeneration
    const url = new URL(this.membersUrlValue, window.location.origin)
    url.searchParams.set('limit', '50')
    if (this.memberCursor) url.searchParams.set('cursor', this.memberCursor)

    const response = await fetch(url, { credentials: 'same-origin' })
    if (!response.ok) {
      if (generation === this.membersGeneration) {
        showSnackbar(
          '#share-snackbar',
          this.element.dataset.transError || 'Failed to load members.',
          SnackbarDuration.error,
        )
      }
      return false
    }

    const data = await response.json()
    // The dialog was reopened meanwhile: this page belongs to the old list.
    if (generation !== this.membersGeneration) return false

    const listElement = document.getElementById(this.listElementIdValue)
    const isStudioAdmin = this.element.dataset.isStudioAdmin === 'true'
    data.data?.forEach((member) => {
      listElement.appendChild(this._renderMember(member, isStudioAdmin))
    })
    this.memberCursor = data.has_more ? data.next_cursor : null
    this.loadMoreTarget.hidden = !this.memberCursor
    return true
  }

  async loadBannedMembers() {
    if (this._loadingBans) return
    this._loadingBans = true
    try {
      const url = new URL(
        this.membersUrlValue.replace(/\/members$/, '/banned-members'),
        window.location.origin,
      )
      url.searchParams.set('limit', '50')
      if (this.bannedCursor) url.searchParams.set('cursor', this.bannedCursor)
      const response = await fetch(url, { credentials: 'same-origin' })
      if (!response.ok) throw new Error('Could not load banned members')
      const data = await response.json()
      data.data.forEach((member) => {
        const li = document.createElement('li')
        li.className = 'studio-banned-member d-flex align-items-center gap-3 my-2'
        const userId = encodeURIComponent(member.user_id)
        li.innerHTML = `
          <a href="${escapeAttr(studioPageUrl(`/user/${userId}`))}">${escapeHtml(member.username)}</a>
          <button type="button" class="btn btn-outline-primary"
                  data-action="studio--member-list#unbanMember"
                  data-url="${escapeAttr(`${this.membersUrlValue}/${userId}/unban`)}">
            ${escapeHtml(this.element.dataset.transUnbanMember)}
          </button>`
        this.bannedListTarget.appendChild(li)
      })
      this.bannedCursor = data.has_more ? data.next_cursor : null
      this.bannedLoadMoreTarget.hidden = !this.bannedCursor
      this.bannedSectionTarget.hidden = this.bannedListTarget.children.length === 0
    } catch (e) {
      console.error('Failed to load banned members:', e)
      showSnackbar('#share-snackbar', this.element.dataset.transUnbanFailed, SnackbarDuration.error)
    } finally {
      this._loadingBans = false
    }
  }

  async unbanMember(event) {
    const button = event.currentTarget
    if (button.disabled) return
    button.disabled = true
    try {
      const response = await fetch(button.dataset.url, {
        method: 'POST',
        credentials: 'same-origin',
      })
      if (response.status === 403) {
        await handleStudio403(response, this.element.dataset.transUnbanFailed)
        return
      }
      if (response.status !== 204) throw new Error('Could not remove studio ban')
      button.closest('.studio-banned-member').remove()
      this.bannedSectionTarget.hidden =
        this.bannedListTarget.children.length === 0 && !this.bannedCursor
    } catch (e) {
      console.error('Failed to remove studio ban:', e)
      showSnackbar('#share-snackbar', this.element.dataset.transUnbanFailed, SnackbarDuration.error)
    } finally {
      button.disabled = false
    }
  }

  _renderMember(member, isStudioAdmin) {
    const li = document.createElement('li')
    li.className = 'member__list-entry'

    const profileUrl = escapeAttr(studioPageUrl(`/user/${member.user_id}`))

    const adminIndicator =
      member.role === 'admin'
        ? `<div>
        <i class="material-icons member__list-entry__admin-indicator">admin_panel_settings</i>
        <a href="${profileUrl}">${escapeHtml(member.username)}</a>
      </div>`
        : `<a href="${profileUrl}">${escapeHtml(member.username)}</a>`

    const projectCount = member.studio_project_count || 0
    const transNoProjects = this.element.dataset.transNoStudioProjects || 'No studio projects'
    const transOneProject = this.element.dataset.transOneStudioProject || '1 studio project'
    const transNProjects = this.element.dataset.transNStudioProjects || '%count% studio projects'
    let projectCountText = transNoProjects
    if (projectCount === 1) {
      projectCountText = transOneProject
    } else if (projectCount > 1) {
      projectCountText = transNProjects.replace('%count%', String(projectCount))
    }

    let adminButtons = ''
    if (isStudioAdmin && member.role !== 'admin') {
      const transPromote = this.element.dataset.transPromoteMember || 'Promote'
      const transBan = this.element.dataset.transBanMember || 'Remove'
      const transPromoteFailed = this.element.dataset.transPromotionFailed || 'Promotion failed'
      const transBanFailed = this.element.dataset.transBanFailed || 'Ban failed'
      const promoteUrl = `${this.membersUrlValue}/${encodeURIComponent(member.user_id)}/promote`
      const banUrl = `${this.membersUrlValue}/${encodeURIComponent(member.user_id)}/ban`

      adminButtons = `
        <div class="member__list-entry__admin-buttons">
          <md-icon-button id="member-admin-menu-button-${escapeAttr(String(member.user_id))}"
                          class="member__list-entry__admin-button"
                  data-action="click->studio--member-list#openAdminMenu"
                  aria-label="Member actions"><span class="material-icons">more_vert</span></md-icon-button>
          <md-menu anchor="member-admin-menu-button-${escapeAttr(String(member.user_id))}" positioning="popover">
              <md-menu-item class="member__list-entry__admin-button__promote"
                  data-action="click->studio--member-list#promoteMemberToAdmin"
                  data-url="${escapeAttr(promoteUrl)}"
                  data-user-id="${escapeAttr(String(member.user_id))}"
                  data-error-message="${escapeAttr(transPromoteFailed)}">
                <span slot="start" class="material-icons">upgrade</span>
                <span slot="headline" class="member__list-entry__admin-buttons__text">${escapeHtml(transPromote)}</span>
              </md-menu-item>
              <md-menu-item class="member__list-entry__admin-button__ban"
                  data-action="click->studio--member-list#banUserFromStudio"
                  data-url="${escapeAttr(banUrl)}"
                  data-user-id="${escapeAttr(String(member.user_id))}"
                  data-error-message="${escapeAttr(transBanFailed)}">
                <span slot="start" class="material-icons text-danger">delete</span>
                <span slot="headline" class="member__list-entry__admin-buttons__text">${escapeHtml(transBan)}</span>
              </md-menu-item>
          </md-menu>
        </div>`
    } else if (isStudioAdmin && member.role === 'admin') {
      const transDemote = this.element.dataset.transDemoteMember || 'Demote'
      const transDemoteFailed = this.element.dataset.transDemotionFailed || 'Demotion failed'
      const demoteUrl = `${this.membersUrlValue}/${encodeURIComponent(member.user_id)}/demote`

      adminButtons = `
        <div class="member__list-entry__admin-buttons">
          <md-icon-button id="member-admin-menu-button-${escapeAttr(String(member.user_id))}"
                          class="member__list-entry__admin-button"
                  data-action="click->studio--member-list#openAdminMenu"
                  aria-label="Member actions"><span class="material-icons">more_vert</span></md-icon-button>
          <md-menu anchor="member-admin-menu-button-${escapeAttr(String(member.user_id))}" positioning="popover">
              <md-menu-item class="member__list-entry__admin-button__demote"
                  data-action="click->studio--member-list#demoteAdminToMember"
                  data-url="${escapeAttr(demoteUrl)}"
                  data-user-id="${escapeAttr(String(member.user_id))}"
                  data-error-message="${escapeAttr(transDemoteFailed)}">
                <span slot="start" class="material-icons text-warning">arrow_downward</span>
                <span slot="headline" class="member__list-entry__admin-buttons__text">${escapeHtml(transDemote)}</span>
              </md-menu-item>
          </md-menu>
        </div>`
    }

    li.innerHTML = `
      <a href="${profileUrl}">
        ${buildPictureHTML(member.avatar, 'thumb', '/images/default/avatar_default-thumb@1x.webp', 'class="member__list-entry__image" alt=""')}
      </a>
      <div class="ps-3">
        ${adminIndicator}
        <div class="member__list-entry__project-count text-muted small">${escapeHtml(projectCountText)}</div>
      </div>
      ${adminButtons}
    `

    return li
  }

  /**
   * Opening the admin menu on a member card providing actions to modify the member
   *
   * data-action="click->studio--member-list#openAdminMenu"
   *
   * @param event
   */
  openAdminMenu(event) {
    event.currentTarget.parentElement.querySelector('md-menu').open = true
  }

  /**
   * Promoting a member to an admin
   *
   * @param event
   * @returns {Promise<void>}
   */
  async promoteMemberToAdmin(event) {
    await this._confirmAndPostMemberAction(event.currentTarget, {
      defaultTitle: this.element.dataset.transPromoteMember || 'Promote this member to admin?',
      defaultConfirm: this.element.dataset.transPromoteMember || 'Promote',
      defaultCancel: this.element.dataset.transCancel || 'Cancel',
    })
  }

  /**
   * Banning a member from the studio
   *
   * @param event
   * @returns {Promise<void>}
   */
  async banUserFromStudio(event) {
    await this._confirmAndPostMemberAction(event.currentTarget, {
      defaultTitle: this.element.dataset.transBanMember || 'Remove this member from the studio?',
      defaultConfirm: this.element.dataset.transBanMember || 'Remove',
      defaultCancel: this.element.dataset.transCancel || 'Cancel',
    })
  }

  /**
   * Demoting an admin to a regular member
   *
   * @param event
   * @returns {Promise<void>}
   */
  async demoteAdminToMember(event) {
    await this._confirmAndPostMemberAction(event.currentTarget, {
      defaultTitle: this.element.dataset.transDemoteConfirmTitle || 'Demote this admin to member?',
      defaultConfirm: this.element.dataset.transDemoteConfirm || 'Demote',
      defaultCancel: this.element.dataset.transCancel || 'Cancel',
    })
  }

  async _confirmAndPostMemberAction(button, { defaultTitle, defaultConfirm, defaultCancel }) {
    const { url, errorMessage, confirmButton, cancelButton, confirmText } = button.dataset
    let dialogClosed = false
    let dismissed = false
    const restoreFocus = () => {
      if (dialogClosed && dismissed && !button.disabled && button.isConnected) {
        const trigger =
          button
            .closest?.('.member__list-entry__admin-buttons')
            ?.querySelector?.('md-icon-button') ?? button
        trigger.focus()
      }
    }

    await withDisabledButton(button, async () => {
      const { default: Swal } = await import('sweetalert2')
      const result = await Swal.fire({
        title: confirmText || defaultTitle,
        icon: 'warning',
        showCancelButton: true,
        allowOutsideClick: false,
        returnFocus: false,
        didClose: () => {
          dialogClosed = true
          restoreFocus()
        },
        customClass: {
          confirmButton: 'btn btn-primary',
          cancelButton: 'btn btn-outline-primary',
        },
        buttonsStyling: false,
        confirmButtonText: confirmButton || defaultConfirm,
        cancelButtonText: cancelButton || defaultCancel,
      })

      dismissed = Boolean(result.isDismissed)
      if (!result.isConfirmed) {
        return
      }

      try {
        const response = await fetch(url, {
          method: 'POST',
          credentials: 'same-origin',
        })

        if (response.status === 403) {
          await handleStudio403(response, errorMessage)
          return
        }

        if (response.status !== 204) {
          showSnackbar('#share-snackbar', errorMessage, SnackbarDuration.error)
          return
        }

        window.location.reload()
      } catch (error) {
        console.error('Studio member action failed:', error)
        showSnackbar('#share-snackbar', errorMessage, SnackbarDuration.error)
      }
    })

    // The close callback and the button guard can finish in either order.
    restoreFocus()
  }
}
