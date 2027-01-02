import '../Components/TabBar'
import './Profile.css'
import { escapeAttr, escapeHtml } from '../Components/HtmlEscape'
import { withDisabledButton } from '../Components/PendingButton'
import { buildPictureHTML } from '../Layout/ImageVariants'
import { SnackbarDuration, showSnackbar } from '../Layout/Snackbar'

document.addEventListener('DOMContentLoaded', () => {
  const container = document.querySelector('.js-follower-overview')
  if (!container) return

  const userId = container.dataset.userId
  const baseUrl = container.dataset.baseUrl || ''
  const theme = container.dataset.theme || 'pocketcode'
  const loginUrl = container.dataset.loginUrl
  const userRole = container.dataset.userRole || 'guest'
  const viewerId = container.dataset.viewerId

  const trans = {
    somethingWentWrong: container.dataset.somethingWentWrongError,
    followError: container.dataset.followError,
    unfollowError: container.dataset.unfollowError,
    accountNotVerified: container.dataset.accountNotVerified,
    accountSuspended: container.dataset.accountSuspended,
    rateLimited: container.dataset.rateLimited,
    unfollowButton: container.dataset.unfollowButton,
    unfollowQuestion: container.dataset.unfollowQuestion,
    cancelButton: container.dataset.cancelButton,
    follows: container.dataset.transFollows,
    follow: container.dataset.transFollow,
    followsMe: container.dataset.transFollowsMe,
  }

  async function showVerificationAlert(message) {
    const { default: Swal } = await import('sweetalert2')
    Swal.fire({
      text: message,
      icon: 'warning',
      customClass: { confirmButton: 'btn btn-primary' },
      buttonsStyling: false,
    })
  }

  function renderFollowerCard(user, showFollowsMe, itemClassPrefix) {
    const avatarFallback = `${baseUrl}/images/default/avatar_default-thumb@1x.webp`
    const profileUrl = `${baseUrl}/${escapeAttr(theme)}/user/${escapeAttr(user.id)}`
    const itemClass = `${itemClassPrefix}-${escapeAttr(user.id)}`

    let followsMeHtml = ''
    if (showFollowsMe && user.follows_you) {
      followsMeHtml = `
        <div class="d-inline">
          <i class="material-icons info-icon">done</i> ${escapeHtml(trans.followsMe)}
        </div>`
    }

    let buttonHtml = ''
    // Nobody can follow themselves, so the viewer's own card gets no button
    if (userRole !== 'guest' && user.id !== viewerId) {
      if (user.is_following) {
        buttonHtml = `
          <button class="btn btn-outline-primary btn-block unfollow-btn mt-0"
                  data-user-id="${escapeAttr(user.id)}" data-user-name="${escapeAttr(user.username)}">
            ${escapeHtml(trans.follows)}
          </button>`
      } else {
        buttonHtml = `
          <button class="btn btn-primary btn-block follow-btn mt-0"
                  data-user-id="${escapeAttr(user.id)}">
            ${escapeHtml(trans.follow)}
          </button>`
      }
    }

    return `
      <div class="col-12 my-3 ${itemClass}">
        <div class="follower-item">
          <div class="follower-item__avatar">
            <a href="${profileUrl}">
              ${buildPictureHTML(user.avatar, 'thumb', avatarFallback, 'class="round" alt="" loading="lazy"')}
            </a>
          </div>
          <div class="follower-item__text">
            <a href="${profileUrl}">
              <span class="h4">${escapeHtml(user.username)}</span>
              <div class="text-muted d-flex gap-3">
                <span><i class="material-icons" style="font-size: inherit; vertical-align: middle; margin-right: 2px;">code</i> ${user.project_count ?? 0}</span>
                ${user.follower_count !== undefined ? `<span><i class="material-icons" style="font-size: inherit; vertical-align: middle; margin-right: 2px;">people</i> ${user.follower_count}</span>` : ''}
              </div>
              <div class="text-muted text-uppercase follower-item__info">
                ${followsMeHtml}
              </div>
            </a>
          </div>
          ${buttonHtml ? `<div class="follower-item__action">${buttonHtml}</div>` : ''}
        </div>
      </div>`
  }

  function updateTabCounts(totalFollowers, totalFollowing) {
    const followersCount = document.getElementById('followers-count')
    const followingCount = document.getElementById('following-count')
    if (followersCount) followersCount.textContent = totalFollowers
    if (followingCount) followingCount.textContent = totalFollowing
  }

  function removeSkeletons(container) {
    container.querySelectorAll('.js-skeleton').forEach((el) => {
      el.remove()
    })
  }

  function createFollowList(endpoint, prefix) {
    const cards = document.getElementById(`${prefix}-cards`)
    const empty = document.getElementById(`no-${endpoint}`)
    if (!cards || !empty) return

    const loadMore = document.createElement('button')
    loadMore.id = `${endpoint}-load-more`
    loadMore.type = 'button'
    loadMore.className = 'btn btn-outline-primary mb-5'
    loadMore.hidden = true
    loadMore.textContent = container.dataset.loadMore
    loadMore.setAttribute('aria-controls', cards.id)
    const actions = document.createElement('div')
    actions.className = 'text-center'
    actions.append(loadMore)
    cards.after(actions)

    let request
    let nextCursor = null
    let failedAppend = null
    const displayedIds = new Set()

    async function load(append = false) {
      if (append && (request || !nextCursor)) return

      request?.abort()
      const current = new AbortController()
      request = current
      loadMore.disabled = true
      // A refresh (after follow/unfollow) reloads as many users as "Load more" already showed.
      const shownCount = append ? 0 : displayedIds.size
      let cursor = append ? nextCursor : null
      const users = []

      try {
        let page
        do {
          const params = cursor ? `?${new URLSearchParams({ cursor })}` : ''
          const response = await fetch(`${baseUrl}/api/users/${userId}/${endpoint}${params}`, {
            credentials: 'same-origin',
            signal: current.signal,
          })
          if (!response.ok) throw new Error(`HTTP ${response.status}`)
          page = await response.json()
          if (current.signal.aborted) return
          users.push(...page.data)
          cursor = page.has_more ? page.next_cursor : null
        } while (cursor && users.length < shownCount)

        if (!append) {
          cards.replaceChildren()
          displayedIds.clear()
          empty.classList.toggle('d-none', users.length > 0)
        }
        for (const user of users) {
          if (displayedIds.has(user.id)) continue
          cards.insertAdjacentHTML('beforeend', renderFollowerCard(user, false, `${prefix}-item`))
          displayedIds.add(user.id)
        }

        updateTabCounts(page.total_followers, page.total_following)
        nextCursor = cursor
        failedAppend = null
        loadMore.textContent = container.dataset.loadMore
        loadMore.hidden = !nextCursor
      } catch (error) {
        if (current.signal.aborted) return
        console.error('Failed to load follower data:', error)
        removeSkeletons(cards)
        // Retry the failed operation, including the initial load or a full list refresh.
        failedAppend = append
        loadMore.textContent = container.dataset.tryAgain
        loadMore.hidden = false
        showSnackbar('#share-snackbar', trans.somethingWentWrong, SnackbarDuration.error)
      } finally {
        if (request === current) {
          request = null
          loadMore.disabled = false
        }
      }
    }

    loadMore.addEventListener('click', () => {
      if (!request) load(failedAppend ?? true)
    })
    return load
  }

  const loadFollowers = createFollowList('followers', 'follower')
  const loadFollowing = createFollowList('following', 'following')

  function loadFollowData() {
    return Promise.all([loadFollowers?.(), loadFollowing?.()])
  }

  function updateProfileHeaderButtons(targetUserId, isFollowing) {
    if (targetUserId !== userId) return
    const followBtn = document.querySelector('.profile-follow')
    const followsBtn = document.querySelector('.profile-follows')
    if (followBtn) followBtn.style.display = isFollowing ? 'none' : 'block'
    if (followsBtn) followsBtn.style.display = isFollowing ? 'block' : 'none'
  }

  async function handleFollow(targetUserId) {
    if (userRole === 'guest') {
      window.location.href = loginUrl
      return
    }

    const url = `${baseUrl}/api/users/${targetUserId}/follow`
    await fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
      .then((response) => {
        if (response.ok) {
          updateProfileHeaderButtons(targetUserId, true)
          // The button stays disabled until the lists show the new state
          return loadFollowData()
        } else if (response.status === 401) {
          window.location.href = loginUrl
        } else if (response.status === 429) {
          showSnackbar(
            '#share-snackbar',
            trans.rateLimited || "You're following/unfollowing too quickly. Please wait a moment.",
          )
        } else if (response.status === 403) {
          return response
            .json()
            .then((body) => {
              if (body?.error?.message === 'Email verification required.') {
                showVerificationAlert(trans.accountNotVerified)
              } else if (body?.error?.message === 'Your account has been suspended.') {
                showVerificationAlert(trans.accountSuspended)
              } else {
                showSnackbar(
                  '#share-snackbar',
                  trans.somethingWentWrong + trans.followError,
                  SnackbarDuration.error,
                )
              }
            })
            .catch(() =>
              showSnackbar(
                '#share-snackbar',
                trans.somethingWentWrong + trans.followError,
                SnackbarDuration.error,
              ),
            )
        } else {
          throw new Error(`Request failed with status:${response.status}`)
        }
      })
      .catch((error) => {
        showSnackbar(
          '#share-snackbar',
          trans.somethingWentWrong + trans.followError,
          SnackbarDuration.error,
        )
        console.error('Follow failed:', error)
      })
  }

  async function handleUnfollow(button) {
    let dialogClosed = false
    let dismissed = false
    const restoreFocus = () => {
      if (dialogClosed && dismissed && !button.disabled && button.isConnected) button.focus()
    }

    await withDisabledButton(button, async () => {
      const { userId, userName } = button.dataset
      const { default: Swal } = await import('sweetalert2')
      const result = await Swal.fire({
        title: trans.unfollowQuestion,
        icon: 'question',
        showCancelButton: true,
        allowOutsideClick: false,
        returnFocus: false,
        didClose: () => {
          dialogClosed = true
          restoreFocus()
        },
        confirmButtonText: trans.unfollowButton.replace('%username%', () => escapeHtml(userName)),
        cancelButtonText: trans.cancelButton,
        customClass: {
          confirmButton: 'btn btn-primary',
          cancelButton: 'btn btn-outline-primary',
        },
        buttonsStyling: false,
      })
      dismissed = result.isDismissed
      if (result.value) await requestUnfollow(userId)
    })

    // The close callback and the button guard can finish in either order.
    restoreFocus()
  }

  function requestUnfollow(targetUserId) {
    const url = `${baseUrl}/api/users/${targetUserId}/unfollow`
    return fetch(url, {
      method: 'DELETE',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
      .then((response) => {
        if (response.ok || response.status === 204) {
          updateProfileHeaderButtons(targetUserId, false)
          return loadFollowData()
        } else if (response.status === 401) {
          window.location.href = loginUrl
        } else if (response.status === 429) {
          showSnackbar(
            '#share-snackbar',
            trans.rateLimited || "You're following/unfollowing too quickly. Please wait a moment.",
          )
        } else if (response.status === 403) {
          return response
            .json()
            .then((body) => {
              if (body?.error?.message === 'Email verification required.') {
                showVerificationAlert(trans.accountNotVerified)
              } else if (body?.error?.message === 'Your account has been suspended.') {
                showVerificationAlert(trans.accountSuspended)
              } else {
                showSnackbar(
                  '#share-snackbar',
                  trans.somethingWentWrong + trans.unfollowError,
                  SnackbarDuration.error,
                )
              }
            })
            .catch(() =>
              showSnackbar(
                '#share-snackbar',
                trans.somethingWentWrong + trans.unfollowError,
                SnackbarDuration.error,
              ),
            )
        } else {
          throw new Error(`Request failed with status:${response.status}`)
        }
      })
      .catch((error) => {
        showSnackbar(
          '#share-snackbar',
          trans.somethingWentWrong + trans.unfollowError,
          SnackbarDuration.error,
        )
        console.error('Unfollow failed:', error)
      })
  }

  // Event delegation for follow/unfollow buttons
  document.querySelector('.tab-content')?.addEventListener('click', (e) => {
    const followBtn = e.target.closest('.follow-btn')
    if (followBtn) {
      e.preventDefault()
      e.stopImmediatePropagation()
      withDisabledButton(followBtn, () => handleFollow(followBtn.dataset.userId))
      return
    }

    const unfollowBtn = e.target.closest('.unfollow-btn')
    if (unfollowBtn) {
      e.preventDefault()
      e.stopImmediatePropagation()
      handleUnfollow(unfollowBtn)
    }
  })

  // Handle follow/unfollow buttons in profile header via event delegation
  // (buttons may be rendered dynamically by ProfilePage.js after DOMContentLoaded)
  document.querySelector('.profile')?.addEventListener('click', (e) => {
    const followBtn = e.target.closest('.profile-follow.follow-btn')
    if (followBtn) {
      e.preventDefault()
      e.stopImmediatePropagation()
      withDisabledButton(followBtn, () => handleFollow(followBtn.dataset.userId))
      return
    }

    const unfollowBtn = e.target.closest('.profile-follows.unfollow-btn')
    if (unfollowBtn) {
      e.preventDefault()
      e.stopImmediatePropagation()
      handleUnfollow(unfollowBtn)
    }
  })

  // Skip follower data loading if either user is a minor
  const profileContainer = document.querySelector('.js-profile')
  const viewerIsMinor = profileContainer?.dataset.viewerIsMinor === 'true'
  const profileIsMinor = profileContainer?.dataset.profileIsMinor === 'true'
  if (!viewerIsMinor && !profileIsMinor) {
    loadFollowData()
  }
})
