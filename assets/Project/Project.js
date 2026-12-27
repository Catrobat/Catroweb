import { Modal, Tab } from 'bootstrap'
import { ApiDeleteFetch, ApiFetch } from '../Api/ApiHelper'
import '@material/web/iconbutton/icon-button.js'
import '@material/web/menu/menu-item.js'
import '@material/web/menu/menu.js'
import ProjectApi from '../Api/ProjectApi'
import { escapeAttr, escapeHtml } from '../Components/HtmlEscape'
import { redirect } from '../Components/RedirectButton'
import { SnackbarDuration, showSnackbar } from '../Layout/Snackbar'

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
    const urlPattern = /(https?|ftp):\/\/[\w?=&./+\-;#~%]+/g
    document.querySelectorAll('#description').forEach((element) => {
      const text = element.textContent
      const fragment = document.createDocumentFragment()
      let lastIndex = 0
      let match

      // biome-ignore lint/suspicious/noAssignInExpressions: idiomatic regex exec loop
      while ((match = urlPattern.exec(text)) !== null) {
        if (match.index > lastIndex) {
          appendLines(fragment, text.slice(lastIndex, match.index))
        }
        const url = match[0]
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
        fragment.appendChild(document.createTextNode(' '))
        lastIndex = urlPattern.lastIndex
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

    // Show progress state
    showDownloadState('progress', suffix)
    updateProgressBar(suffix, 0)

    const controller = new AbortController()
    activeDownloads[suffix] = controller

    fetch(downloadUrl, {
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`Download failed with status ${response.status}`)
        }

        const contentLength = response.headers.get('Content-Length')
        const total = contentLength ? parseInt(contentLength, 10) : 0

        if (!response.body || total === 0) {
          // Fallback: no streaming support or unknown size
          return response.blob().then((blob) => {
            updateProgressBar(suffix, 100)
            return blob
          })
        }

        const reader = response.body.getReader()
        let received = 0
        const chunks = []

        function read() {
          return reader.read().then(({ done, value }) => {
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
        delete activeDownloads[suffix]

        // Trigger browser download
        const url = window.URL.createObjectURL(blob)
        const a = document.createElement('a')
        a.style.display = 'none'
        a.href = url
        a.download = filename
        document.body.appendChild(a)
        a.click()
        window.URL.revokeObjectURL(url)
        a.remove()

        // Switch to complete state
        showDownloadState('complete', suffix)
      })
      .catch((error) => {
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
        closeDetail()
        openedFrom?.querySelector('button')?.focus()
      }
    })

    projectLikeCounter.addEventListener('click', (event) => counterClickAction(event, false))
    projectLikeCounterSmall.addEventListener('click', (event) => counterClickAction(event, true))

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
  let reactionsModalSession = 0

  function mapReactionEntries(entries) {
    return (entries || []).map((entry) => ({
      user: {
        id: entry.user?.id || '',
        name: entry.user?.username || '',
      },
      types: entry.types || [],
    }))
  }

  function renderReactionRows(content, entries) {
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

    entries.forEach((like) => {
      const likeDiv = document.createElement('div')
      likeDiv.className = 'reaction'

      const likeLink = document.createElement('a')
      likeLink.href = profileUrl.replace('USERID', like.user.id)
      likeLink.textContent = like.user.name
      likeDiv.appendChild(likeLink)

      const likeTypes = document.createElement('div')
      likeTypes.className = 'types'
      likeDiv.appendChild(likeTypes)

      like.types.forEach((type) => {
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

  function fetchReactionsPage(apiType, cursor) {
    const params = new URLSearchParams({ limit: '100' })
    if (apiType) {
      params.set('type', apiType)
    }
    if (cursor) {
      params.set('cursor', cursor)
    }
    const separator = apiReactionsUsersUrl.includes('?') ? '&' : '?'
    return fetch(`${apiReactionsUsersUrl}${separator}${params.toString()}`, {
      method: 'GET',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
      },
    }).then((response) => {
      if (!response.ok) {
        throw new Error(`HTTP ${response.status}`)
      }
      return response.json()
    })
  }

  function counterClickAction(_event, small) {
    // A double click would otherwise open the dialog twice, leaving a second backdrop that blocks the page.
    if (reactionsRequestPending) {
      return
    }
    reactionsRequestPending = true
    const session = ++reactionsModalSession
    const spinner = small
      ? document.getElementById('project-reactions-spinner-small')
      : document.getElementById('project-reactions-spinner')
    spinner.classList.remove('d-none')

    fetchReactionsPage(null, null)
      .then((responseData) => {
        if (session !== reactionsModalSession) return
        // Transform new API response to old format for compatibility
        const data = mapReactionEntries(responseData.data)

        if (!Array.isArray(data)) {
          showErrorAlert()
          console.error('Invalid data returned by apiReactionsUsersUrl', responseData)
          return
        }

        const modal = document.getElementById('project-like-modal')
        const bootstrapModal = Modal.getOrCreateInstance(modal)
        const firstTabEl = document.querySelector('#reaction-modal-tab li:first-child button')
        const firstTab = new Tab(firstTabEl)
        firstTab.show()

        const hasMoreAll = Boolean(responseData.has_more)
        const loadMoreLabel = modal.dataset.transLoadMore || 'Load More'
        const apiTypeByTab = {
          all: null,
          'thumbs-up': 'thumbs_up',
          smile: 'smile',
          love: 'love',
          wow: 'wow',
        }

        const tabStates = {
          all: {
            cursor: responseData.next_cursor || null,
            hasMore: hasMoreAll,
            loaded: true,
            loading: false,
            loadedCount: data.length,
          },
          'thumbs-up': {
            cursor: null,
            hasMore: hasMoreAll,
            loaded: !hasMoreAll,
            loading: false,
            loadedCount: 0,
          },
          smile: {
            cursor: null,
            hasMore: hasMoreAll,
            loaded: !hasMoreAll,
            loading: false,
            loadedCount: 0,
          },
          love: {
            cursor: null,
            hasMore: hasMoreAll,
            loaded: !hasMoreAll,
            loading: false,
            loadedCount: 0,
          },
          wow: {
            cursor: null,
            hasMore: hasMoreAll,
            loaded: !hasMoreAll,
            loading: false,
            loadedCount: 0,
          },
        }

        const syncLoadMoreButton = (tabKey, content) => {
          content.querySelector('.js-reactions-load-more')?.remove()
          const state = tabStates[tabKey]
          if (!state.hasMore) return

          const loadMoreBtn = document.createElement('button')
          loadMoreBtn.type = 'button'
          loadMoreBtn.className = 'btn btn-outline-primary btn-sm w-100 mt-2 js-reactions-load-more'
          loadMoreBtn.textContent = loadMoreLabel
          loadMoreBtn.addEventListener('click', () => loadTabPage(tabKey))
          content.appendChild(loadMoreBtn)
        }

        const loadTabPage = (tabKey) => {
          const state = tabStates[tabKey]
          if (state.loading || (!state.hasMore && state.loaded)) return

          const tab = modal.querySelector(`button#${tabKey}-tab`)
          const content = modal.querySelector(`#${tabKey}-tab-content`)
          const loadMoreBtn = content.querySelector('.js-reactions-load-more')
          state.loading = true
          if (loadMoreBtn) loadMoreBtn.disabled = true

          fetchReactionsPage(apiTypeByTab[tabKey], state.cursor)
            .then((pageData) => {
              if (session !== reactionsModalSession) return
              const entries = mapReactionEntries(pageData.data)
              loadMoreBtn?.remove()
              renderReactionRows(content, entries)
              state.loaded = true
              state.loadedCount += entries.length
              state.hasMore = Boolean(pageData.has_more)
              state.cursor = pageData.next_cursor || null

              if (!state.hasMore) {
                tab.querySelector('span').textContent = String(state.loadedCount)
                if (state.loadedCount === 0 && tabKey !== 'all') {
                  if (document.activeElement === tab || tab.classList?.contains('active')) {
                    firstTab.show()
                    firstTabEl.focus?.()
                  }
                  tab.parentElement.style.display = 'none'
                  return
                }
              }

              syncLoadMoreButton(tabKey, content)
            })
            .catch((error) => {
              if (session !== reactionsModalSession) return
              showErrorAlert()
              console.error('Failed fetching reaction page', error)
              if (loadMoreBtn) loadMoreBtn.disabled = false
            })
            .finally(() => {
              state.loading = false
            })
        }

        const fnUpdateContent = (type, entries) => {
          const tab = modal.querySelector(`button#${type}-tab`)
          const content = modal.querySelector(`#${type}-tab-content`)
          content.innerHTML = ''

          tab.querySelector('span').textContent = hasMoreAll ? '' : entries.length

          if (!hasMoreAll && entries.length === 0 && type !== 'all') {
            tab.parentElement.style.display = 'none'
            return
          }
          tab.parentElement.style.display = 'block'

          if (!hasMoreAll || type === 'all') {
            renderReactionRows(content, entries)
            syncLoadMoreButton(type, content)
          }
        }

        const thumbsUpData = data.filter((x) => x.types.includes('thumbs_up'))
        const smileData = data.filter((x) => x.types.includes('smile'))
        const loveData = data.filter((x) => x.types.includes('love'))
        const wowData = data.filter((x) => x.types.includes('wow'))

        fnUpdateContent('all', data)
        fnUpdateContent('thumbs-up', thumbsUpData)
        fnUpdateContent('smile', smileData)
        fnUpdateContent('love', loveData)
        fnUpdateContent('wow', wowData)

        modal
          .querySelectorAll('#reaction-modal-tab button[data-bs-toggle="tab"]')
          .forEach((btn) => {
            const tabKey = btn.id.replace(/-tab$/, '')
            btn.onclick = hasMoreAll
              ? () => {
                  if (session === reactionsModalSession && !tabStates[tabKey].loaded) {
                    loadTabPage(tabKey)
                  }
                }
              : null
          })

        bootstrapModal.show()
      })
      .catch((error) => {
        showErrorAlert()
        console.error('Failed fetching like list', error)
      })
      .finally(() => {
        // d-none (not an inline style), so the next click can show the spinner again.
        document.getElementById('project-reactions-spinner').classList.add('d-none')
        document.getElementById('project-reactions-spinner-small').classList.add('d-none')
        reactionsRequestPending = false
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
          return fetch(apiReactionsUrl, {
            method: 'GET',
            headers: { Accept: 'application/json' },
          }).then((r) => r.json())
        }
        // Handle other errors
        throw new Error(`Request failed with status ${response.status}`)
      })
      .then((data) => {
        if (!data) return

        // Both pickers (small and large layout) show the same reactions, so keep both in step
        const isActive = likeAction === likeActionAdd
        for (const detail of [projectLikeDetail, projectLikeDetailSmall]) {
          const typeBtn = detail.querySelector(`.btn[data-like-type="${likeType}"]`)
          typeBtn.classList.toggle('active', isActive)
          typeBtn.setAttribute('aria-pressed', String(isActive))
        }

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
      .then((r) => r.json())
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
            404: deleteItem.dataset.transNotFound,
          },
        ).run()
      })
    })
  }
})
