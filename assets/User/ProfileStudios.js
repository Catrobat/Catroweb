import { shareOrCopy } from '../Components/ClipboardHelper'
import { escapeAttr, escapeHtml } from '../Components/HtmlEscape'
import { withDisabledButton } from '../Components/PendingButton'
import { buildPictureHTML } from '../Layout/ImageVariants'
import { handleAccountState403 } from '../Security/AccountStateErrorHandler'
import './ProfileStudios.css'

document.addEventListener('DOMContentLoaded', () => {
  const container = document.querySelector('.js-profile-studios')
  if (!container) return

  const userId = container.dataset.userId
  const baseUrl = container.dataset.baseUrl || ''
  const studioDetailsPath = container.dataset.studioDetailsPath || ''
  const isLoggedIn = container.dataset.isLoggedIn === 'true'
  // "My profile" doesn't set the attribute: it only ever lists the viewer's own studios.
  const isOwnProfile = container.dataset.isOwnProfile !== 'false'

  const trans = {
    open: container.dataset.transOpen || 'Open',
    moreOptions: container.dataset.transMoreOptions || 'More options',
    share: container.dataset.transShare || 'Share',
    leave: container.dataset.transLeave || 'Leave',
    shareSuccess: container.dataset.transShareSuccess || 'Link copied!',
    leaveConfirmTitle: container.dataset.transLeaveConfirmTitle || 'Leave studio?',
    leaveConfirm: container.dataset.transLeaveConfirm || 'Leave',
    cancel: container.dataset.transCancel || 'Cancel',
    roleAdmin: container.dataset.transRoleAdmin || 'Admin',
    roleMember: container.dataset.transRoleMember || 'Member',
    pending: container.dataset.transPending || 'Pending',
    cancelRequest: container.dataset.transCancelRequest || 'Cancel Request',
    cancelRequestConfirmTitle:
      container.dataset.transCancelRequestConfirmTitle || 'Cancel join request?',
    loadMore: container.dataset.transLoadMore || 'Load More',
    somethingWentWrong:
      container.dataset.transSomethingWentWrong ||
      'Oops, something did not work. Please try again!',
  }

  async function showRequestError(response) {
    if (response.status === 403) {
      await handleAccountState403(response, {
        unverified: container.dataset.transAccountNotVerified,
        suspended: container.dataset.transAccountSuspended,
        error: trans.somethingWentWrong,
      })
      return
    }
    const { showSnackbar, SnackbarDuration } = await import('../Layout/Snackbar')
    showSnackbar('#share-snackbar', trans.somethingWentWrong, SnackbarDuration.error)
  }

  function truncate(text, maxLength) {
    if (text.length <= maxLength) return text
    return `${text.substring(0, maxLength).trimEnd()}…`
  }

  function renderStudioCard(studio) {
    const id = escapeAttr(studio.id || '')
    const name = escapeHtml(studio.name || '')
    const description = escapeHtml(truncate(studio.description || '', 100))
    const membersCount = parseInt(studio.members_count, 10) || 0
    const projectsCount = parseInt(studio.projects_count, 10) || 0
    const isPublic = studio.is_public !== false
    const isMember = studio.is_member === true
    const detailUrl = studioDetailsPath.replace('__ID__', id)
    const userRole = studio.user_role || null
    // Join requests only apply to private studios; a leftover one on a public studio is ignored.
    const joinRequestStatus = isPublic ? null : studio.join_request_status || null

    // Pills
    let pills = ''
    if (userRole === 'admin') {
      pills +=
        '<span class="studios-list-item--pill studios-list-item--pill-admin">' +
        escapeHtml(trans.roleAdmin) +
        '</span>'
    }
    if (joinRequestStatus === 'pending') {
      pills +=
        '<span class="studios-list-item--pill studios-list-item--pill-pending">' +
        escapeHtml(trans.pending) +
        '</span>'
    }

    // Action area (dropdown menu)
    let menuItems =
      '<a href="' +
      escapeAttr(detailUrl) +
      '" class="projects-list-item--dropdown-item">' +
      '<i class="material-icons">open_in_new</i>' +
      escapeHtml(trans.open) +
      '</a>' +
      '<button class="projects-list-item--dropdown-item" data-action="share" data-studio-id="' +
      id +
      '" data-studio-url="' +
      escapeAttr(detailUrl) +
      '">' +
      '<i class="material-icons">share</i>' +
      escapeHtml(trans.share) +
      '</button>'

    if (isLoggedIn && userRole && userRole !== 'admin') {
      menuItems +=
        '<div class="projects-list-item--dropdown-divider"></div>' +
        '<button class="projects-list-item--dropdown-item text-danger" data-action="leave" data-studio-id="' +
        id +
        '">' +
        '<i class="material-icons">logout</i>' +
        escapeHtml(trans.leave) +
        '</button>'
    }

    if (isLoggedIn && joinRequestStatus === 'pending' && !isMember) {
      menuItems +=
        '<div class="projects-list-item--dropdown-divider"></div>' +
        '<button class="projects-list-item--dropdown-item text-danger" data-action="cancel-request" data-studio-id="' +
        id +
        '">' +
        '<i class="material-icons">close</i>' +
        escapeHtml(trans.cancelRequest) +
        '</button>'
    }

    const actionArea =
      '<div class="projects-list-item--actions">' +
      '<button class="btn projects-list-item--menu-btn" type="button" aria-label="' +
      escapeAttr(trans.moreOptions) +
      '" data-studio-id="' +
      id +
      '">' +
      '<i class="material-icons" aria-hidden="true">more_vert</i>' +
      '</button>' +
      '<div class="projects-list-item--dropdown" style="display:none;">' +
      menuItems +
      '</div>' +
      '</div>'

    return (
      '<div class="studios-list-item-wrapper" data-studio-id="' +
      id +
      '">' +
      '<a href="' +
      escapeAttr(detailUrl) +
      '" class="studios-list-item-link">' +
      '<div class="studios-list-item">' +
      buildPictureHTML(
        studio.cover,
        'card',
        '/images/default/screenshot-card@1x.webp',
        'class="img-fluid studios-list-item--image" alt=""',
      ) +
      '<div class="studios-list-item--content">' +
      '<div class="studios-list-item--heading">' +
      '<h3>' +
      name +
      '</h3>' +
      (!isPublic
        ? '<div class="studios-list-item--badge"><span class="material-icons">lock</span></div>'
        : '') +
      pills +
      '</div>' +
      '<div class="studios-list-item--icons">' +
      '<div class="studios-list-item--icon-wrapper">' +
      '<span class="material-icons">person</span>' +
      '<span class="studios-list-item--icons-text ms-2">' +
      membersCount +
      '</span>' +
      '</div>' +
      '<div class="studios-list-item--icon-wrapper">' +
      '<span class="material-icons">app_shortcut</span>' +
      '<span class="studios-list-item--icon-text ms-2">' +
      projectsCount +
      '</span>' +
      '</div>' +
      '</div>' +
      (description ? `<p class="text-muted small mb-0 mt-1">${description}</p>` : '') +
      '</div>' +
      '</div>' +
      '</a>' +
      actionArea +
      '</div>'
    )
  }

  async function removeStudioMembership(cardsContainer, emptyContainer, studioId, errorContext) {
    try {
      const resp = await fetch(`${baseUrl}/api/studios/${encodeURIComponent(studioId)}/leave`, {
        method: 'DELETE',
        credentials: 'same-origin',
      })
      if (resp.ok) {
        const wrapper = cardsContainer.querySelector(`[data-studio-id="${CSS.escape(studioId)}"]`)
        if (!isOwnProfile) {
          // The profile owner is still a member: only the viewer's own membership ended.
          const leaveButton = wrapper.querySelector('[data-action="leave"]')
          leaveButton.previousElementSibling.remove() // the divider above it
          leaveButton.remove()
          const members = wrapper.querySelector('.studios-list-item--icons-text')
          members.textContent = Math.max(0, parseInt(members.textContent, 10) - 1)
          return
        }
        if (wrapper) wrapper.remove()
        const studiosCount = document.getElementById('studios-count')
        if (studiosCount) {
          const current = parseInt(studiosCount.textContent, 10) || 0
          studiosCount.textContent = Math.max(0, current - 1)
        }
        const loadMore = document.getElementById('studios-load-more')
        if (
          emptyContainer &&
          cardsContainer.children.length === 0 &&
          (!loadMore || loadMore.hidden)
        ) {
          emptyContainer.classList.remove('d-none')
          emptyContainer.classList.add('d-block')
        }
      } else {
        await showRequestError(resp)
      }
    } catch (err) {
      console.error(`${errorContext}:`, err)
      const { showSnackbar } = await import('../Layout/Snackbar')
      showSnackbar('#share-snackbar', trans.somethingWentWrong, 3000)
    }
  }

  function bindActions(cardsContainer, emptyContainer) {
    document.addEventListener('click', () => {
      cardsContainer.querySelectorAll('.projects-list-item--dropdown').forEach((d) => {
        d.style.display = 'none'
      })
    })

    cardsContainer.addEventListener('click', async (e) => {
      const menuBtn = e.target.closest('.projects-list-item--menu-btn')
      if (menuBtn) {
        e.preventDefault()
        e.stopPropagation()
        const dropdown = menuBtn.nextElementSibling
        const isOpen = dropdown.style.display !== 'none'
        cardsContainer.querySelectorAll('.projects-list-item--dropdown').forEach((d) => {
          d.style.display = 'none'
        })
        dropdown.style.display = isOpen ? 'none' : 'block'
        return
      }

      const actionBtn = e.target.closest('[data-action]')
      if (!actionBtn) return

      e.preventDefault()
      e.stopPropagation()
      const dropdown = actionBtn.closest('.projects-list-item--dropdown')
      if (dropdown) dropdown.style.display = 'none'

      const action = actionBtn.dataset.action

      if (action === 'share') {
        const studioUrl = window.location.origin + actionBtn.dataset.studioUrl
        shareOrCopy(studioUrl, () => {
          import('../Layout/Snackbar').then(({ showSnackbar }) => {
            showSnackbar('#share-snackbar', trans.shareSuccess)
          })
        })
      }

      if (action === 'leave') {
        const studioId = actionBtn.dataset.studioId
        await withDisabledButton(actionBtn, async () => {
          const { default: Swal } = await import('sweetalert2')
          const result = await Swal.fire({
            title: trans.leaveConfirmTitle,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: trans.leaveConfirm,
            cancelButtonText: trans.cancel,
            customClass: {
              confirmButton: 'btn btn-danger',
              cancelButton: 'btn btn-outline-primary',
            },
            buttonsStyling: false,
            didClose: () => {
              if (actionBtn.isConnected) actionBtn.focus()
            },
          })
          if (result.isConfirmed) {
            await removeStudioMembership(
              cardsContainer,
              emptyContainer,
              studioId,
              'Failed to leave studio',
            )
          }
        })
      }

      if (action === 'cancel-request') {
        const studioId = actionBtn.dataset.studioId
        await withDisabledButton(actionBtn, async () => {
          const { default: Swal } = await import('sweetalert2')
          const result = await Swal.fire({
            title: trans.cancelRequestConfirmTitle,
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: trans.cancelRequest,
            cancelButtonText: trans.cancel,
            customClass: {
              confirmButton: 'btn btn-primary',
              cancelButton: 'btn btn-outline-primary',
            },
            buttonsStyling: false,
            didClose: () => {
              if (actionBtn.isConnected) actionBtn.focus()
            },
          })
          if (result.isConfirmed) {
            await removeStudioMembership(
              cardsContainer,
              emptyContainer,
              studioId,
              'Failed to cancel request',
            )
          }
        })
      }
    })
  }

  function appendCards(cardsContainer, studios, displayedIds) {
    studios.forEach((studio) => {
      // Never show a studio twice, whatever a later page returns.
      if (displayedIds.has(studio.id)) return
      displayedIds.add(studio.id)
      cardsContainer.insertAdjacentHTML('beforeend', renderStudioCard(studio))
    })
  }

  function renderList(cardsContainer, emptyContainer, studios, displayedIds) {
    cardsContainer.innerHTML = ''
    if (studios.length === 0) {
      emptyContainer.classList.remove('d-none')
      emptyContainer.classList.add('d-block')
    } else {
      emptyContainer.classList.remove('d-block')
      emptyContainer.classList.add('d-none')
      appendCards(cardsContainer, studios, displayedIds)
    }
  }

  function loadStudios() {
    const studioCards = document.getElementById('studio-cards')
    const noStudios = document.getElementById('no-studios')

    if (!studioCards) return

    const studiosUrl = `${baseUrl}/api/users/${userId}/studios`

    // The API sends one page (20 studios by default); the tab count is the total.
    const loadMore = document.createElement('button')
    loadMore.id = 'studios-load-more'
    loadMore.type = 'button'
    loadMore.className = 'btn btn-outline-primary mb-5'
    loadMore.hidden = true
    loadMore.textContent = trans.loadMore
    loadMore.setAttribute('aria-controls', studioCards.id)
    const actions = document.createElement('div')
    actions.className = 'text-center'
    actions.append(loadMore)
    studioCards.after(actions)

    const displayedIds = new Set()
    let nextCursor = null

    function fetchPage(cursor) {
      const params = cursor ? `?${new URLSearchParams({ cursor })}` : ''
      return fetch(studiosUrl + params, { credentials: 'same-origin' }).then((r) => {
        if (!r.ok) throw new Error(`HTTP ${r.status}`)
        return r.json()
      })
    }

    function updateLoadMore(data) {
      nextCursor = data.has_more ? data.next_cursor : null
      loadMore.hidden = !nextCursor
    }

    bindActions(studioCards, noStudios)

    loadMore.addEventListener('click', () => {
      if (loadMore.disabled || !nextCursor) return
      loadMore.disabled = true
      fetchPage(nextCursor)
        .then((data) => {
          appendCards(studioCards, data.data || [], displayedIds)
          updateLoadMore(data)
        })
        .catch(async (error) => {
          console.error('Failed to load more studios:', error)
          const { showSnackbar, SnackbarDuration } = await import('../Layout/Snackbar')
          showSnackbar('#share-snackbar', trans.somethingWentWrong, SnackbarDuration.error)
        })
        .finally(() => {
          loadMore.disabled = false
        })
    })

    fetchPage(null)
      .then((data) => {
        const studios = data.data || []
        const total = data.total ?? studios.length

        const studiosCount = document.getElementById('studios-count')
        if (studiosCount) studiosCount.textContent = total

        renderList(studioCards, noStudios, studios, displayedIds)
        updateLoadMore(data)
      })
      .catch((error) => {
        console.error('Failed to load user studios:', error)
        const studiosCount = document.getElementById('studios-count')
        if (studiosCount) studiosCount.textContent = '-'

        if (noStudios) {
          noStudios.textContent = trans.somethingWentWrong
          noStudios.classList.remove('d-none')
          noStudios.classList.add('d-block')
        }
        if (studioCards) studioCards.innerHTML = ''
      })
  }

  loadStudios()
})
