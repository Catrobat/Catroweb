import { Modal, Tab } from 'bootstrap'
import { ApiDeleteFetch, ApiFetch } from '../Api/ApiHelper'
import { saveBlob } from '../Components/SaveBlob.js'
import '@material/web/iconbutton/icon-button.js'
import '@material/web/menu/menu-item.js'
import '@material/web/menu/menu.js'
import ProjectApi from '../Api/ProjectApi'
import { escapeAttr, escapeHtml } from '../Components/HtmlEscape'
import { redirect } from '../Components/RedirectButton'
import { SnackbarDuration, showSnackbar } from '../Layout/Snackbar'
import {
  accountState403Message,
  handleAccountState403,
} from '../Security/AccountStateErrorHandler.js'
import { findLinks } from './DescriptionLinks.js'

export const Project = (config) => {
  const {
    projectId,
    userRole,
    loginUrl,
    apiReactionUrl,
    apiReactionsUrl,
    apiReactionsUsersUrl,
    likeActionAdd,
    likeActionRemove,
    profileUrl,
    wowWhite,
    wowBlack,
    reactionsText,
    downloadErrorText,
  } = config
  createLinks()

  // -------------------------- FileHelper

  function createLinks() {
    document.querySelectorAll('#description').forEach((element) => {
      const text = element.textContent
      const fragment = document.createDocumentFragment()
      let lastIndex = 0

      for (const { start, url } of findLinks(text)) {
        if (start > lastIndex) {
          appendLines(fragment, text.slice(lastIndex, start))
        }
        const a = document.createElement('a')
        try {
          const parsed = new URL(url)
          if (['http:', 'https:', 'ftp:'].includes(parsed.protocol)) {
            a.href = parsed.href
          }
        } catch {
          // invalid URL — leave href empty so link is inert
        }
        a.target = '_blank'
        a.rel = 'noopener noreferrer'
        a.textContent = url
        fragment.appendChild(a)
        lastIndex = start + url.length
      }

      // No link: keep the server-rendered text (and its <br>s) instead of replacing it,
      // which would also count as a new, later LCP paint.
      if (lastIndex === 0) {
        return
      }
      if (lastIndex < text.length) {
        appendLines(fragment, text.slice(lastIndex))
      }

      element.textContent = ''
      element.appendChild(fragment)
    })
  }

  // The server renders line breaks as <br>\n; textContent keeps only the \n, so put the <br>s back
  function appendLines(fragment, text) {
    text.split('\n').forEach((line, i) => {
      if (i > 0) {
        fragment.appendChild(document.createElement('br'))
      }
      fragment.appendChild(document.createTextNode(line))
    })
  }

  // -------------------------- Redirect Buttons
  document.querySelectorAll('.js-redirect-button').forEach((button) => {
    button.addEventListener('click', (e) => {
      redirect(
        e.currentTarget.dataset.url,
        e.currentTarget.dataset.buttonId,
        e.currentTarget.dataset.spinnerId,
        e.currentTarget.dataset.iconId,
      )
    })
  })

  // -------------------------- Download
  const activeDownloads = {}

  document.querySelectorAll('.js-btn-project-download').forEach((button) => {
    button.addEventListener('click', (e) => {
      const btn = e.currentTarget
      downloadWithProgress(
        btn.dataset.pathUrl,
        `${btn.dataset.projectId}.catrobat`,
        btn.dataset.projectId,
        btn.dataset.suffix || '',
        btn.dataset.isWebview === 'true',
        btn.dataset.isSupported === 'true',
        btn.dataset.isNotSupportedTitle,
        btn.dataset.isNotSupportedText,
      )
    })
  })

  document.querySelectorAll('.js-btn-download-cancel').forEach((button) => {
    button.addEventListener('click', (e) => {
      const suffix = e.currentTarget.dataset.suffix || ''
      if (activeDownloads[suffix]) {
        activeDownloads[suffix].abort()
        delete activeDownloads[suffix]
        showDownloadState('default', suffix)
      }
    })
  })

  document.querySelectorAll('.js-btn-download-open').forEach((button) => {
    button.addEventListener('click', () => {
      const deepLink = `${window.location.origin + window.location.pathname.replace(/\/+$/, '')}?download`
      window.location.href = deepLink
    })
  })

  function showDownloadState(state, suffix) {
    const defaultBtn = document.getElementById(`projectDownloadButton${suffix}`)
    const progressEl = document.getElementById(`downloadProgress${suffix}`)
    const completeBtn = document.getElementById(`downloadComplete${suffix}`)

    if (!defaultBtn || !progressEl || !completeBtn) return

    defaultBtn.classList.toggle('d-none', state !== 'default')
    progressEl.classList.toggle('d-none', state !== 'progress')
    completeBtn.classList.toggle('d-none', state !== 'complete')
  }

  function updateProgressBar(suffix, percent) {
    const bar = document.getElementById(`downloadProgressBar${suffix}`)
    const text = document.getElementById(`downloadProgressText${suffix}`)
    const btn = document.getElementById(`projectDownloadButton${suffix}`)
    const downloadingText = btn
      ? btn.dataset.transDownloading || 'Downloading...'
      : 'Downloading...'

    if (bar) {
      bar.style.width = `${percent}%`
    }
    if (text) {
      text.textContent = `${downloadingText.replace('...', '')} ${Math.round(percent)}%`
    }
  }

  function downloadWithProgress(
    downloadUrl,
    filename,
    _downloadProjectId,
    suffix,
    isWebView = false,
    supported = true,
    isNotSupportedTitle = '',
    isNotSupportedText = '',
  ) {
    // Older app version do not support new features and projects that use them
    if (isWebView && !supported) {
      showProjectIsNotSupportedMessage(isNotSupportedTitle, isNotSupportedText)
      return
    }

    if (activeDownloads[suffix]) return

    // Show progress state
    showDownloadState('progress', suffix)
    updateProgressBar(suffix, 0)

    const controller = new AbortController()
    activeDownloads[suffix] = controller
    // A cancelled request can settle after a new download has started.
    const isActive = () => activeDownloads[suffix] === controller

    fetch(downloadUrl, {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then((response) => {
        if (!isActive()) return
        if (!response.ok) {
          throw new Error(`Download failed with status ${response.status}`)
        }

        const contentLength = response.headers.get('Content-Length')
        const total = contentLength ? parseInt(contentLength, 10) : 0

        if (!response.body || total === 0) {
          // Fallback: no streaming support or unknown size
          return response.blob().then((blob) => {
            if (isActive()) updateProgressBar(suffix, 100)
            return blob
          })
        }

        const reader = response.body.getReader()
        let received = 0
        const chunks = []

        function read() {
          return reader.read().then(({ done, value }) => {
            if (!isActive()) return
            if (done) {
              updateProgressBar(suffix, 100)
              const blob = new Blob(chunks)
              return blob
            }

            chunks.push(value)
            received += value.length
            const percent = Math.min((received / total) * 100, 100)
            updateProgressBar(suffix, percent)

            return read()
          })
        }

        return read()
      })
      .then((blob) => {
        if (!isActive()) return

        // Trigger browser download
        saveBlob(blob, filename)

        // Switch to complete state
        showDownloadState('complete', suffix)
        delete activeDownloads[suffix]
      })
      .catch((error) => {
        if (!isActive()) return
        delete activeDownloads[suffix]
        if (error.name === 'AbortError') {
          // User cancelled, already reset by cancel handler
          return
        }
        showDownloadFailedSnackbar(downloadErrorText, filename)
        showDownloadState('default', suffix)
      })
  }

  function showDownloadFailedSnackbar(errorText, filename) {
    showSnackbar('#share-snackbar', errorText, SnackbarDuration.error)
    console.error(`Downloading ${filename} failed`)
  }

  async function showProjectIsNotSupportedMessage(isNotSupportedTitle, isNotSupportedText) {
    const { default: Swal } = await import('sweetalert2')
    Swal.fire({
      icon: 'error',
      title: isNotSupportedTitle,
      text: isNotSupportedText,
      customClass: {
        confirmButton: 'btn btn-primary',
      },
      buttonsStyling: false,
      allowOutsideClick: false,
    }).then()
  }

  // -------------------------- Project Likes / Reactions
  // Refactoring would be nice!
  //

  async function showErrorAlert(message) {
    if (typeof message !== 'string' || message === '') {
      message = 'Oops, that did not work. Please try again!'
    }

    const { default: Swal } = await import('sweetalert2')
    Swal.fire({
      icon: 'error',
      title: 'Oops!',
      text: message,
      customClass: {
        confirmButton: 'btn btn-primary',
      },
      buttonsStyling: false,
      allowOutsideClick: false,
    })
  }

  let projectLikeCounter, projectLikeButton, projectLikeDetail
  let projectLikeCounterSmall, projectLikeButtonsSmall, projectLikeDetailSmall

  function initProjectLike() {
    let detailOpened = false
    // The reaction buttons whose click opened the picker, so Escape can hand the focus back to them
    let openedFrom = null

    const container = document.getElementById('project-like')

    projectLikeButton = container.querySelector('#project-like-buttons')
    projectLikeDetail = container.querySelector('#project-like-detail')
    projectLikeCounter = container.querySelector('#project-like-counter')

    projectLikeButton.addEventListener('click', () => {
      if (projectLikeDetail.style.display === 'flex') {
        return
      }
      projectLikeDetail.style.display = 'flex'
      detailOpened = true
      openedFrom = projectLikeButton
    })

    const containerSmall = document.getElementById('project-like-small')
    projectLikeButtonsSmall = containerSmall.querySelector('#project-like-buttons-small')
    projectLikeDetailSmall = containerSmall.querySelector('#project-like-detail-small')
    projectLikeCounterSmall = containerSmall.querySelector('#project-like-counter-small')

    projectLikeButtonsSmall.addEventListener('click', () => {
      if (projectLikeDetailSmall.style.display === 'flex') {
        return
      }
      projectLikeDetailSmall.style.display = 'flex'
      detailOpened = true
      openedFrom = projectLikeButtonsSmall
    })

    const closeDetail = () => {
      projectLikeDetail.style.display = 'none'
      projectLikeDetailSmall.style.display = 'none'
      detailOpened = false
    }

    document.body.addEventListener('mousedown', (event) => {
      if (!detailOpened) {
        return
      }
      const isClickInsideDetail =
        projectLikeDetail.contains(event.target) || projectLikeDetailSmall.contains(event.target)
      if (!isClickInsideDetail) {
        closeDetail()
      }
    })

    // Keyboard users cannot click outside: Escape closes the reaction picker. The focused picker button is
    // hidden by that, so the focus goes back to the reaction button instead of being lost.
    document.body.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && detailOpened) {
        // Handled here: the sidebar stays open
        event.preventDefault()
        closeDetail()
        openedFrom?.querySelector('button')?.focus()
      }
    })

    projectLikeCounter.addEventListener('click', (event) => counterClickAction(event, false))
    projectLikeCounterSmall.addEventListener('click', (event) => counterClickAction(event, true))

    document.querySelectorAll('#reaction-modal-tab button').forEach((tabButton) => {
      tabButton.addEventListener('shown.bs.tab', () =>
        showReactionTab(tabButton.id.replace(/-tab$/, '')),
      )
    })
    document
      .getElementById('project-reactions-show-more')
      .addEventListener('click', () => loadReactionUsers(activeReactionTab, reactionsGeneration))
    document.getElementById('project-like-modal').addEventListener('hide.bs.modal', () => {
      reactionsGeneration++
    })

    projectLikeDetail.querySelectorAll('.btn').forEach((button) => {
      button.addEventListener('click', detailsAction)
    })
    projectLikeDetailSmall.querySelectorAll('.btn').forEach((button) => {
      button.addEventListener('click', detailsActionSmall)
    })

    fetchInitialReactions()

    // A guest's reaction survives the login, for the next project page only: it is removed on the first read, so a
    // reaction left behind on another project is never sent later without the user clicking again.
    const pendingReaction = sessionStorage.getItem('pendingReaction')
    if (pendingReaction && userRole !== 'guest') {
      sessionStorage.removeItem('pendingReaction')
      try {
        const reaction = JSON.parse(pendingReaction)
        // Only execute if it's for the current project
        if (reaction?.projectId === projectId) {
          // Execute the pending reaction immediately (synchronously)
          // This ensures it happens as part of page initialization
          const typeMap = { thumbs_up: 1, smile: 2, love: 3, wow: 4 }
          const likeType = typeMap[reaction.type] || reaction.type
          // The test uses the small (mobile) version, so pass those elements
          sendProjectLike(
            likeType,
            reaction.action,
            projectLikeButtonsSmall,
            projectLikeCounterSmall,
            true,
          )
        }
      } catch (e) {
        console.error('Failed to process pending reaction', e)
      }
    }
  }

  let reactionsRequestPending = false
  // Each opening of the dialog starts a new generation, and closing it ends the current one, so a request that
  // finishes later changes nothing.
  let reactionsGeneration = 0
  let reactionTabs = {}
  let activeReactionTab = 'all'
  // The reaction types of the users shown in this opening, and the summary fetched for it: a tab whose list is
  // not fully loaded yet is offered when either reports its type.
  let reactionTypesSeen = new Set()
  let reactionsDialogSummary = null
  const reactionTypesByTab = {
    'thumbs-up': 'thumbs_up',
    smile: 'smile',
    love: 'love',
    wow: 'wow',
  }

  function counterClickAction(_event, small) {
    // A double click would otherwise open the dialog twice, leaving a second backdrop that blocks the page.
    if (reactionsRequestPending) {
      return
    }
    reactionsRequestPending = true
    const spinner = small
      ? document.getElementById('project-reactions-spinner-small')
      : document.getElementById('project-reactions-spinner')
    spinner.classList.remove('d-none')

    const generation = ++reactionsGeneration
    resetReactionTabs()

    loadReactionUsers('all', generation)
      .then((users) => {
        if (!users) {
          return
        }
        if (reactionTabs.all.hasMore) {
          // Reaction types whose users are all on later pages are only known from the summary
          loadReactionsDialogSummary(generation)
        } else {
          // Everyone fits on the first page: fill the other tabs from it instead of asking again
          for (const [tab, type] of Object.entries(reactionTypesByTab)) {
            appendReactionUsers(
              tab,
              users.filter((entry) => entry.types.includes(type)),
            )
            reactionTabs[tab].hasMore = false
            reactionTabs[tab].settled = true
          }
        }
        updateReactionTabs()

        const modal = document.getElementById('project-like-modal')
        Tab.getOrCreateInstance(document.getElementById('all-tab')).show()
        updateReactionsShowMore()
        Modal.getOrCreateInstance(modal).show()
      })
      .finally(() => {
        // d-none (not an inline style), so the next click can show the spinner again.
        document.getElementById('project-reactions-spinner').classList.add('d-none')
        document.getElementById('project-reactions-spinner-small').classList.add('d-none')
        reactionsRequestPending = false
      })
  }

  function resetReactionTabs() {
    activeReactionTab = 'all'
    reactionTabs = {}
    reactionTypesSeen = new Set()
    reactionsDialogSummary = null
    for (const tab of ['all', ...Object.keys(reactionTypesByTab)]) {
      reactionTabs[tab] = { cursor: null, hasMore: true, loading: false, settled: false, users: 0 }
      document.getElementById(`${tab}-tab-content`).innerHTML = ''
    }
    updateReactionTabs()
  }

  /**
   * Shows each tab's number only once its list is fully loaded, as the number of users listed: the summary counts
   * reactions of accounts the list leaves out too. A type tab is shown while it lists users, or while its list is
   * incomplete and the loaded users or the summary report its type.
   */
  function updateReactionTabs() {
    for (const [tab, state] of Object.entries(reactionTabs)) {
      const tabButton = document.getElementById(`${tab}-tab`)
      tabButton.querySelector('span').textContent = state.hasMore ? '' : state.users
      const type = reactionTypesByTab[tab]
      if (!type) {
        continue
      }
      const reported = reactionTypesSeen.has(type) || (reactionsDialogSummary?.[type] ?? 0) > 0
      tabButton.parentElement.style.display =
        state.users > 0 || (state.hasMore && reported) ? 'block' : 'none'
    }

    const activeTabButton = document.getElementById(`${activeReactionTab}-tab`)
    if (activeTabButton.parentElement.style.display === 'none') {
      // Focus on the hidden tab, its list or Show more would be lost: it moves to the All tab, as Bootstrap's
      // keyboard navigation focuses the tab it shows.
      const focused = document.activeElement
      const hadFocus =
        activeTabButton.contains(focused) ||
        document.getElementById(`${activeReactionTab}-tab-content`).contains(focused) ||
        document.getElementById('project-reactions-show-more') === focused
      const allTabButton = document.getElementById('all-tab')
      Tab.getOrCreateInstance(allTabButton).show()
      if (hadFocus) {
        allTabButton.focus()
      }
    }
  }

  function loadReactionsDialogSummary(generation) {
    fetch(apiReactionsUrl, {
      method: 'GET',
      headers: { Accept: 'application/json' },
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`Request failed with status ${response.status}`)
        }
        return response.json()
      })
      .then((summary) => {
        if (generation === reactionsGeneration) {
          reactionsDialogSummary = summary
          updateReactionTabs()
        }
      })
      // The dialog works without it: the tabs of the types already loaded stay available
      .catch((error) => console.error('Failed fetching reaction summary', error))
  }

  function showReactionTab(tab) {
    activeReactionTab = tab
    if (!reactionTabs[tab].settled) {
      loadReactionUsers(tab, reactionsGeneration)
    }
    updateReactionsShowMore()
  }

  /**
   * Loads the next page of a tab. Resolves to the page's users, or null if it failed or belongs to an
   * earlier opening of the dialog.
   */
  function loadReactionUsers(tab, generation) {
    const state = reactionTabs[tab]
    if (state.loading || !state.hasMore) {
      return Promise.resolve(null)
    }
    state.loading = true
    updateReactionsShowMore()

    const params = new URLSearchParams({ limit: '100' })
    if (reactionTypesByTab[tab]) {
      params.set('type', reactionTypesByTab[tab])
    }
    if (state.cursor) {
      params.set('cursor', state.cursor)
    }

    return fetch(`${apiReactionsUsersUrl}?${params}`, {
      method: 'GET',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
      },
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`Request failed with status ${response.status}`)
        }
        return response.json()
      })
      .then((page) => {
        if (generation !== reactionsGeneration) {
          return null
        }
        if (!Array.isArray(page.data)) {
          throw new Error('Invalid data returned by apiReactionsUsersUrl')
        }
        const users = page.data.map((entry) => ({ ...entry, types: entry.types || [] }))
        appendReactionUsers(tab, users)
        state.cursor = page.has_more ? page.next_cursor : null
        state.hasMore = Boolean(state.cursor)
        updateReactionTabs()
        return users
      })
      .catch((error) => {
        if (generation === reactionsGeneration) {
          showErrorAlert()
          console.error('Failed fetching like list', error)
        }
        return null
      })
      .finally(() => {
        // A closed dialog keeps its state until the next opening replaces it
        if (generation === reactionsGeneration) {
          state.loading = false
          state.settled = true
          updateReactionsShowMore()
        }
      })
  }

  function updateReactionsShowMore() {
    const state = reactionTabs[activeReactionTab]
    const showMore = document.getElementById('project-reactions-show-more')
    showMore.hidden = !state.settled || !state.hasMore
    showMore.disabled = state.loading
  }

  function appendReactionUsers(tab, users) {
    const content = document.getElementById(`${tab}-tab-content`)
    reactionTabs[tab].users += users.length
    for (const entry of users) {
      for (const type of entry.types) {
        reactionTypesSeen.add(type)
      }
    }

    const iconMapping = {
      thumbs_up: 'thumb_up',
      smile: 'sentiment_very_satisfied',
      love: 'favorite',
      wow: 'wow',
    }
    const iconMappingClasses = {
      thumbs_up: 'thumbs-up',
      smile: 'smile',
      love: 'love',
      wow: 'wow',
    }

    users.forEach((entry) => {
      const likeDiv = document.createElement('div')
      likeDiv.className = 'reaction'

      const likeLink = document.createElement('a')
      likeLink.href = profileUrl.replace('USERID', entry.user?.id || '')
      likeLink.textContent = entry.user?.username || ''
      likeDiv.appendChild(likeLink)

      const likeTypes = document.createElement('div')
      likeTypes.className = 'types'
      likeDiv.appendChild(likeTypes)

      entry.types.forEach((type) => {
        if (type !== 'wow') {
          const icon = document.createElement('i')
          icon.className = `material-icons md-18 ${iconMappingClasses[type]}`
          icon.textContent = iconMapping[type]
          likeTypes.appendChild(icon)
        } else {
          const img = document.createElement('IMG')
          img.src = wowBlack
          img.className = 'wow wow-reaction-modal'
          img.alt = 'Wow Reaction'
          likeTypes.appendChild(img)
        }
      })

      content.appendChild(likeDiv)
    })
  }

  function detailsAction(event) {
    event.preventDefault()
    const action = this.classList.contains('active') ? likeActionRemove : likeActionAdd
    sendProjectLike(this.dataset.likeType, action, projectLikeButton, projectLikeCounter, false)
  }

  function detailsActionSmall(event) {
    event.preventDefault()
    const action = this.classList.contains('active') ? likeActionRemove : likeActionAdd
    sendProjectLike(
      this.dataset.likeType,
      action,
      projectLikeButtonsSmall,
      projectLikeCounterSmall,
      true,
    )
  }

  function sendProjectLike(likeType, likeAction, likeButtons, likeCounter, smallScreen) {
    // Map numeric type to string type name
    const typeMap = { 1: 'thumbs_up', 2: 'smile', 3: 'love', 4: 'wow' }
    const typeName = typeMap[likeType] || likeType

    if (userRole === 'guest') {
      // Store pending reaction before redirecting to login
      sessionStorage.setItem(
        'pendingReaction',
        JSON.stringify({
          projectId: projectId,
          type: typeName,
          action: likeAction,
        }),
      )
      // Redirect to login - use reactions summary page as return URL
      window.location.href = loginUrl
      return false
    }

    const isAdd = likeAction === likeActionAdd
    let url = apiReactionUrl
    if (!isAdd) {
      url = `${apiReactionUrl}?type=${encodeURIComponent(typeName)}`
    }

    // Use ApiFetch to include JWT Bearer token for authenticated requests
    const apiFetch = new ApiFetch(
      url,
      isAdd ? 'POST' : 'DELETE',
      isAdd ? { type: typeName } : undefined,
    )
    apiFetch
      .generateAuthenticatedFetch()
      .then((response) => {
        if (response.status === 401) {
          window.location.href = loginUrl
          throw new Error('Unauthorized')
        }
        if (response.status === 429) {
          const msg =
            document.querySelector('.js-project')?.dataset.transRateLimited ||
            "You're reacting too quickly. Please wait a moment."
          showErrorAlert(msg)
          return undefined
        }
        if (response.status === 403) {
          return response
            .json()
            .then((body) => {
              if (body?.error?.message === 'Email verification required.') {
                const msg =
                  document.querySelector('.js-project')?.dataset.transAccountNotVerified ||
                  'Please make sure you are logged in and your account\u2019s email is verified.'
                showErrorAlert(msg)
              } else if (body?.error?.message === 'Your account has been suspended.') {
                const msg =
                  document.querySelector('.js-project')?.dataset.transAccountSuspended ||
                  'Your account has been suspended due to community reports.'
                showErrorAlert(msg)
              } else {
                showErrorAlert()
              }
            })
            .catch(() => showErrorAlert())
        }
        // Both POST (201/200) and DELETE (204) need to fetch summary for updated counts
        // POST returns ReactionResponse with just {type}, DELETE returns 204 No Content
        if (response.ok) {
          // Both pickers (small and large layout) show the same reactions, so keep both in step
          const isActive = likeAction === likeActionAdd
          for (const detail of [projectLikeDetail, projectLikeDetailSmall]) {
            const typeBtn = detail.querySelector(`.btn[data-like-type="${likeType}"]`)
            typeBtn.classList.toggle('active', isActive)
            typeBtn.setAttribute('aria-pressed', String(isActive))
          }

          return fetch(apiReactionsUrl, {
            method: 'GET',
            headers: { Accept: 'application/json' },
          })
            .then((r) => {
              if (!r.ok) {
                throw new Error(`HTTP ${r.status}`)
              }
              return r.json()
            })
            .catch((error) => {
              console.error('Failed to refresh reactions summary', error)
              return null
            })
        }
        // Handle other errors
        throw new Error(`Request failed with status ${response.status}`)
      })
      .then((data) => {
        if (!data) return

        const iconSize = smallScreen ? 'md-24' : 'md-28'
        updateReactionButtons(data, likeButtons, likeCounter, iconSize)
      })
      .catch((error) => {
        if (error.message !== 'Unauthorized') {
          console.error('Like failure', error)
          showErrorAlert()
        }
      })
  }

  function updateReactionButtons(data, likeButtons, likeCounter, iconSize) {
    const totalCount = data.total || 0
    likeCounter.textContent = `${totalCount} ${reactionsText}`

    if (totalCount === 0) {
      likeCounter.classList.add('d-none')
    } else {
      likeCounter.classList.remove('d-none')
    }

    const activeLikeTypes = data.active_types || []
    if (!Array.isArray(activeLikeTypes) || activeLikeTypes.length === 0) {
      likeButtons.innerHTML = `<button type="button" class="btn btn-primary btn-round d-inline-flex justify-content-center" aria-label="${escapeAttr(reactionsText)}">
                <i class="material-icons thumbs-up ${iconSize}" aria-hidden="true">thumb_up</i></button>`
    } else {
      const label = `aria-label="${escapeAttr(reactionsText)}"`
      let html = ''
      if (activeLikeTypes.includes('thumbs_up')) {
        html += `<button type="button" class="btn btn-primary btn-round d-inline-flex justify-content-center" ${label}>
                    <i class="material-icons thumbs-up ${iconSize}" aria-hidden="true">thumb_up</i></button>`
      }
      if (activeLikeTypes.includes('smile')) {
        html += `<button type="button" class="btn btn-primary btn-round d-inline-flex justify-content-center" ${label}>
                    <i class="material-icons smile ${iconSize}" aria-hidden="true">sentiment_very_satisfied</i></button>`
      }
      if (activeLikeTypes.includes('love')) {
        html += `<button type="button" class="btn btn-primary btn-round d-inline-flex justify-content-center" ${label}>
                    <i class="material-icons love ${iconSize}" aria-hidden="true">favorite</i></button>`
      }
      if (activeLikeTypes.includes('wow')) {
        html += `<button type="button" class="btn btn-primary btn-round d-inline-flex justify-content-center align-items-center" id="wow-reaction" ${label}>
                    <img src="${wowWhite}" id="${iconSize === 'md-24' ? 'wow-reaction-img-small' : 'wow-reaction-img'}" class="wow" alt=""></button>`
      }
      likeButtons.innerHTML = html
    }
  }

  function fetchInitialReactions() {
    fetch(apiReactionsUrl, {
      method: 'GET',
      headers: { Accept: 'application/json' },
    })
      .then((r) => {
        if (!r.ok) {
          throw new Error(`HTTP ${r.status}`)
        }
        return r.json()
      })
      .then((data) => {
        updateReactionButtons(data, projectLikeButton, projectLikeCounter, 'md-28')
        updateReactionButtons(data, projectLikeButtonsSmall, projectLikeCounterSmall, 'md-24')

        // Mark active user reactions on the detail buttons
        const userReactions = data.user_reactions || []
        const typeNumToName = { 1: 'thumbs_up', 2: 'smile', 3: 'love', 4: 'wow' }
        const allDetailBtns = [
          ...projectLikeDetail.querySelectorAll('.btn[data-like-type]'),
          ...projectLikeDetailSmall.querySelectorAll('.btn[data-like-type]'),
        ]
        allDetailBtns.forEach((btn) => {
          const typeName = typeNumToName[btn.dataset.likeType]
          if (typeName && userReactions.includes(typeName)) {
            btn.classList.add('active')
            btn.setAttribute('aria-pressed', 'true')
          }
        })
      })
      .catch((e) => console.error('Failed to load initial reactions', e))
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initProjectLike)
  } else {
    initProjectLike()
  }
}

// --------------------------------
// Project settings (options menu toggles)

async function confirmAndUpdate(item, confirmText, payload, onSuccess) {
  const projectId = item.dataset.projectId

  const { default: Swal } = await import('sweetalert2')
  Swal.fire({
    title: item.dataset.transConfirmTitle,
    html: confirmText,
    icon: 'warning',
    showCancelButton: true,
    allowOutsideClick: false,
    customClass: {
      confirmButton: 'btn btn-primary',
      cancelButton: 'btn btn-outline-primary',
    },
    buttonsStyling: false,
    confirmButtonText: item.dataset.transConfirmYes,
    cancelButtonText: item.dataset.transCancel,
  }).then((result) => {
    if (!result.value) return

    new ProjectApi().updateProject(projectId, payload, onSuccess)
  })
}

function updateMenuItemUI(item, iconName, textContent) {
  const icon = item.querySelector('[slot="start"]')
  const text = item.querySelector('[slot="headline"]')
  if (icon) icon.textContent = iconName
  if (text) text.textContent = textContent
}

async function editCustomUrl(item) {
  const { default: Swal } = await import('sweetalert2')
  const baseUrl = document.querySelector('#js-api-routing').dataset.baseUrl
  Swal.fire({
    title: item.dataset.transTitle,
    html: `<p>${escapeHtml(item.dataset.transHint)}</p><p class="text-break"><small>${escapeHtml(item.dataset.urlPrefix)}</small></p>`,
    input: 'text',
    inputValue: item.dataset.slug,
    inputAttributes: { maxlength: '50', autocapitalize: 'off', autocorrect: 'off' },
    showCancelButton: true,
    customClass: {
      confirmButton: 'btn btn-primary',
      cancelButton: 'btn btn-outline-primary',
    },
    buttonsStyling: false,
    confirmButtonText: item.dataset.transSave,
    cancelButtonText: item.dataset.transCancel,
    showLoaderOnConfirm: true,
    preConfirm: (value) =>
      submitCustomSlug(baseUrl, item.dataset.projectId, value, item.dataset.transError, Swal),
  }).then((result) => {
    if (!result.isConfirmed) return
    window.location.href = item.dataset.urlPrefix + (result.value || item.dataset.projectId)
  })
}

export async function submitCustomSlug(baseUrl, projectId, value, errorMessage, Swal) {
  const slug = value.trim().toLowerCase()
  try {
    const response = await fetch(`${baseUrl}/api/projects/${projectId}`, {
      method: 'PATCH',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ slug }),
    })
    if (response.ok) return slug
    if (response.status === 403) {
      Swal.showValidationMessage(await accountState403Message(response, {}, errorMessage))
      return false
    }
    const data = await response.json().catch(() => ({}))
    const detail = data?.error?.details?.find((d) => d.field === 'slug')
    Swal.showValidationMessage(detail?.message || errorMessage)
    return false
  } catch {
    Swal.showValidationMessage(errorMessage)
    return false
  }
}

document.addEventListener('DOMContentLoaded', () => {
  const customUrlItem = document.getElementById('top-app-bar__btn-custom-url')
  if (customUrlItem) {
    customUrlItem.addEventListener('click', () => editCustomUrl(customUrlItem))
  }

  const nfkItem = document.getElementById('top-app-bar__btn-toggle-not-for-kids')
  if (nfkItem) {
    nfkItem.addEventListener('click', () => {
      const currentValue = parseInt(nfkItem.dataset.notForKids, 10)

      if (currentValue === 2) {
        showSnackbar(
          '#share-snackbar',
          nfkItem.dataset.transModeratorLocked,
          SnackbarDuration.error,
        )
        return
      }

      const newValue = currentValue === 0
      const confirmText = newValue
        ? nfkItem.dataset.transConfirmMark
        : nfkItem.dataset.transConfirmUnmark

      confirmAndUpdate(nfkItem, confirmText, { not_for_kids: newValue }, () => {
        nfkItem.dataset.notForKids = String(newValue ? 1 : 0)
        updateMenuItemUI(
          nfkItem,
          newValue ? 'no_stroller' : 'child_care',
          newValue ? nfkItem.dataset.transMarkSafe : nfkItem.dataset.transMarkNotForKids,
        )

        // Update thumbnail blur + badge
        const thumbnail = document.getElementById('project-thumbnail-big')
        if (thumbnail) thumbnail.classList.toggle('blurred', newValue)
        const badgesContainer = document.getElementById('project-thumbnail-badges')
        if (badgesContainer) {
          const existing = badgesContainer.querySelector('.project-thumbnail-badge--nfk')
          if (newValue && !existing) {
            const icon = document.createElement('i')
            icon.className = 'material-icons project-thumbnail-badge project-thumbnail-badge--nfk'
            icon.textContent = 'no_accounts'
            badgesContainer.appendChild(icon)
          } else if (!newValue && existing) {
            existing.remove()
          }
        }

        showSnackbar(
          '#share-snackbar',
          newValue ? nfkItem.dataset.transSuccessMarked : nfkItem.dataset.transSuccessUnmarked,
        )
      })
    })
  }

  const visItem = document.getElementById('top-app-bar__btn-toggle-visibility')
  if (visItem) {
    visItem.addEventListener('click', () => {
      const isPrivate = visItem.dataset.private === 'true'
      const newValue = !isPrivate
      const confirmText = newValue
        ? visItem.dataset.transConfirmPrivate
        : visItem.dataset.transConfirmPublic

      confirmAndUpdate(visItem, confirmText, { private: newValue }, () => {
        visItem.dataset.private = String(newValue)
        updateMenuItemUI(
          visItem,
          newValue ? 'lock' : 'lock_open',
          newValue ? visItem.dataset.transSetPublic : visItem.dataset.transSetPrivate,
        )

        // Update lock badge on thumbnail
        const badgesContainer = document.getElementById('project-thumbnail-badges')
        if (badgesContainer) {
          const existing = badgesContainer.querySelector('.project-thumbnail-badge--lock')
          if (newValue && !existing) {
            const icon = document.createElement('i')
            icon.className = 'material-icons project-thumbnail-badge project-thumbnail-badge--lock'
            icon.textContent = 'lock'
            badgesContainer.prepend(icon)
          } else if (!newValue && existing) {
            existing.remove()
          }
        }

        showSnackbar(
          '#share-snackbar',
          newValue ? visItem.dataset.transSuccessPrivate : visItem.dataset.transSuccessPublic,
        )
      })
    })
  }

  const deleteItem = document.getElementById('top-app-bar__btn-delete-project')
  if (deleteItem) {
    deleteItem.addEventListener('click', async () => {
      const projectId = deleteItem.dataset.projectId
      const baseUrl = document.querySelector('#js-api-routing').dataset.baseUrl

      const { default: Swal } = await import('sweetalert2')
      Swal.fire({
        title: deleteItem.dataset.transConfirmTitle,
        html: deleteItem.dataset.transConfirmText,
        icon: 'warning',
        showCancelButton: true,
        allowOutsideClick: false,
        customClass: {
          confirmButton: 'btn btn-danger',
          cancelButton: 'btn btn-outline-primary',
        },
        buttonsStyling: false,
        confirmButtonText: deleteItem.dataset.transConfirmYes,
        cancelButtonText: deleteItem.dataset.transCancel,
      }).then((result) => {
        if (!result.value) return

        new ApiDeleteFetch(
          `${baseUrl}/api/projects/${projectId}`,
          'Delete Project',
          deleteItem.dataset.transError,
          () => {
            window.location.href = `${baseUrl}/`
          },
          {
            403: (response) => handleAccountState403(response, {}, deleteItem.dataset.transError),
            404: deleteItem.dataset.transNotFound,
          },
        ).run()
      })
    })
  }
})
