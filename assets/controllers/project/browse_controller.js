import { Controller } from '@hotwired/stimulus'
import AcceptLanguage from '../../Api/AcceptLanguage'
import { normalizeApiResponse } from '../../Api/ResponseHelper'
import { shareOrCopy } from '../../Components/ClipboardHelper'
import { escapeAttr, escapeHtml } from '../../Components/HtmlEscape'
import { withDisabledButton } from '../../Components/PendingButton'
import { buildPictureHTML } from '../../Layout/ImageVariants'
import { replaceSnackbar, SnackbarDuration } from '../../Layout/Snackbar'
import '../../Components/RetentionTooltip'

/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static values = {
    apiBaseUrl: String,
    projectDetailPath: String,
    uploadPath: String,
    loginPath: String,
    isLoggedIn: Boolean,
    userId: String,
    tag: String,
    extension: String,
  }

  static targets = [
    'myProjects',
    'myProjectsHeader',
    'myProjectsEmpty',
    'myProjectsLoadMore',
    'myProjectsRetry',
    'exploreProjects',
    'exploreProjectsHeader',
    'exploreProjectsRetry',
    'sortContainer',
    'sortButton',
    'sortLabel',
    'sortMenu',
    'loadMore',
  ]

  connect() {
    this.myProjectsCursor = null
    this.hasMoreMyProjects = false
    this.myProjectsLoading = false
    this.exploreCursor = null
    this.hasMoreExplore = true
    this.exploreLoading = false
    this.exploreGeneration = 0
    this._exploreAbortController = null
    this.myProjectsLoaded = false
    this._projectsMap = {}
    this._myProjectIds = new Set()

    const hasFilter = Boolean(this.tagValue || this.extensionValue)
    const allowedSorts = hasFilter
      ? ['recent', 'most_downloaded', 'most_viewed']
      : ['random', 'recent', 'most_downloaded', 'most_viewed']
    const urlSort = new URLSearchParams(window.location.search).get('sort')
    this.exploreCategory = allowedSorts.includes(urlSort)
      ? urlSort
      : hasFilter
        ? 'recent'
        : 'random'
    this._syncSortUI()

    this._onDocumentClick = () => this._closeDropdowns()
    this._onDocumentKeydown = (e) => {
      if (e.key === 'Escape') {
        if (this.hasSortMenuTarget && !this.sortMenuTarget.hidden) {
          e.preventDefault()
        }
        this._closeDropdowns()
      }
    }
    document.addEventListener('click', this._onDocumentClick)
    document.addEventListener('keydown', this._onDocumentKeydown)

    this._readTranslations()

    if (this.isLoggedInValue && !this.tagValue && !this.extensionValue) {
      this._fetchMyProjects()
    }

    this._fetchExploreProjects()
  }

  disconnect() {
    this._exploreAbortController?.abort()
    document.removeEventListener('click', this._onDocumentClick)
    document.removeEventListener('keydown', this._onDocumentKeydown)
  }

  _closeDropdowns() {
    this.element.querySelectorAll('.projects-list-item--dropdown').forEach((d) => {
      d.style.display = 'none'
    })
    this.element.querySelectorAll('.projects-list-item--menu-btn').forEach((b) => {
      b.setAttribute('aria-expanded', 'false')
    })
    if (this.hasSortMenuTarget) {
      const menuFocused = this.sortMenuTarget.contains?.(document.activeElement)
      this.sortMenuTarget.hidden = true
      if (menuFocused && this.hasSortButtonTarget) {
        this.sortButtonTarget.focus?.()
      }
    }
    if (this.hasSortButtonTarget) {
      this.sortButtonTarget.setAttribute('aria-expanded', 'false')
    }
  }

  _syncSortUI() {
    if (this.hasSortMenuTarget) {
      const options = this.sortMenuTarget.querySelectorAll('[data-sort]')
      options.forEach((option) => {
        const isSelected = option.dataset.sort === this.exploreCategory
        option.setAttribute('aria-checked', String(isSelected))
        if (isSelected && this.hasSortLabelTarget) {
          const textEl = option.querySelector('.projects-sort__option-text')
          if (textEl) {
            this.sortLabelTarget.textContent = textEl.textContent.trim()
          }
        }
      })
    }
    this._syncFilterChipLinks()
  }

  _syncFilterChipLinks() {
    if (!this.element?.querySelectorAll) return
    const chips = this.element.querySelectorAll('.projects-filter-chip')
    chips.forEach((chip) => {
      const href = chip.getAttribute?.('href')
      if (!href) return
      const url = new URL(href, window.location.origin || 'http://localhost')
      if (this.exploreCategory && this.exploreCategory !== 'random') {
        url.searchParams.set('sort', this.exploreCategory)
      } else {
        url.searchParams.delete('sort')
      }
      chip.setAttribute('href', `${url.pathname}${url.search}${url.hash}`)
    })
  }

  toggleSortMenu(event) {
    event?.stopPropagation()
    if (!this.hasSortMenuTarget || !this.hasSortButtonTarget) return
    const willOpen = this.sortMenuTarget.hidden
    this._closeDropdowns()
    this.sortMenuTarget.hidden = !willOpen
    this.sortButtonTarget.setAttribute('aria-expanded', String(willOpen))
    if (willOpen) {
      const selectedOption = this.sortMenuTarget.querySelector?.('[data-sort][aria-checked="true"]')
      const firstOption = this.sortMenuTarget.querySelector?.('[role="menuitemradio"]')
      ;(selectedOption || firstOption)?.focus?.()
    }
  }

  onSortMenuKeydown(event) {
    if (!this.hasSortMenuTarget || this.sortMenuTarget.hidden) return
    if (event.key === 'Escape') {
      event.preventDefault()
      this._closeDropdowns()
      return
    }
    const items = Array.from(this.sortMenuTarget.querySelectorAll('[role="menuitemradio"]'))
    if (items.length === 0) return

    const activeItem = items.includes(document.activeElement)
      ? document.activeElement
      : event.target?.closest?.('[role="menuitemradio"]')
    const currentIndex = items.indexOf(activeItem)

    let nextIndex = -1
    if (event.key === 'ArrowDown') {
      nextIndex = currentIndex >= 0 ? (currentIndex + 1) % items.length : 0
    } else if (event.key === 'ArrowUp') {
      nextIndex =
        currentIndex >= 0 ? (currentIndex - 1 + items.length) % items.length : items.length - 1
    } else if (event.key === 'Home') {
      nextIndex = 0
    } else if (event.key === 'End') {
      nextIndex = items.length - 1
    } else {
      return
    }

    event.preventDefault()
    items[nextIndex]?.focus?.()
  }

  async loadMoreMyProjects() {
    if (this.myProjectsLoading || !this.hasMoreMyProjects || !this.myProjectsCursor) {
      return
    }

    const button = this.hasMyProjectsLoadMoreTarget
      ? this.myProjectsLoadMoreTarget.querySelector('button')
      : null
    if (button) button.disabled = true
    try {
      await this._fetchMyProjects(true)
    } finally {
      if (button) button.disabled = false
    }
  }

  async loadMore() {
    if (!this.exploreLoading && this.hasMoreExplore) {
      await this._fetchExploreProjects()
    }
  }

  retryMyProjects(event) {
    return withDisabledButton(event.currentTarget, () => this._fetchMyProjects())
  }

  retryExploreProjects(event) {
    return withDisabledButton(event.currentTarget, () => this._fetchExploreProjects())
  }

  _readTranslations() {
    this.translations = {
      myProjects: this.element.dataset.transMyProjects || 'My Projects',
      explore: this.element.dataset.transExplore || 'Explore Projects',
      noProjects: this.element.dataset.transNoProjects || "You haven't created any projects yet",
      loadMore: this.element.dataset.transLoadMore || 'Load More',
      noExplore: this.element.dataset.transNoExplore || 'No projects found',
      loadError: this.element.dataset.transLoadError || 'Could not load projects.',
      downloads: this.element.dataset.transDownloads || '%downloads% downloads',
      views: this.element.dataset.transViews || '%views% views',
    }
  }

  async _fetchMyProjects(append = false) {
    if (this.myProjectsLoading) {
      return
    }

    this.myProjectsLoading = true

    const params = new URLSearchParams({
      limit: '50',
      attributes:
        'id,name,project_url,screenshot,downloads,views,uploaded_string,retention_days,retention_expiry,private,not_for_kids',
    })
    if (append && this.myProjectsCursor) {
      params.set('cursor', this.myProjectsCursor)
    }

    const url = `${this.apiBaseUrlValue}/projects/user?${params.toString()}`

    try {
      const response = await fetch(url, {
        method: 'GET',
        credentials: 'same-origin',
        headers: {
          Accept: 'application/json',
          'Accept-Language': new AcceptLanguage().get(),
        },
      })

      if (!response.ok) throw new Error(`HTTP ${response.status}`)

      const responseData = await response.json()
      const envelope = normalizeApiResponse(responseData)
      const projects = envelope.data || []

      this.hasMoreMyProjects = Boolean(envelope.has_more && envelope.next_cursor)
      this.myProjectsCursor = this.hasMoreMyProjects ? envelope.next_cursor : null

      this._renderMyProjects(projects, append)
      this._updateMyProjectsLoadMoreButton()
      if (!append) this.myProjectsRetryTarget.hidden = true
    } catch (error) {
      console.error('Error fetching my projects:', error)
      this._removeMyProjectsSkeletons()
      if (!append) this.myProjectsRetryTarget.hidden = false
      replaceSnackbar('#share-snackbar', this.translations.loadError, SnackbarDuration.error)
    } finally {
      this.myProjectsLoading = false
    }
  }

  selectExploreSort(event) {
    const nextSort = event?.currentTarget?.dataset?.sort
    this._closeDropdowns()

    const hasFilter = Boolean(this.tagValue || this.extensionValue)
    const allowedSorts = hasFilter
      ? ['recent', 'most_downloaded', 'most_viewed']
      : ['random', 'recent', 'most_downloaded', 'most_viewed']
    if (!allowedSorts.includes(nextSort) || nextSort === this.exploreCategory) {
      return
    }

    this.exploreCategory = nextSort
    this._syncSortUI()
    this.exploreCursor = null
    this.hasMoreExplore = true
    this.exploreLoading = false
    this.exploreGeneration = (this.exploreGeneration || 0) + 1
    this._exploreAbortController?.abort()
    this._exploreAbortController = null

    const url = new URL(window.location.href)
    url.searchParams.set('sort', nextSort)
    window.history.replaceState({}, '', url.toString())

    if (this.hasExploreProjectsTarget) {
      this.exploreProjectsTarget.innerHTML = ''
    }
    if (this.hasExploreProjectsRetryTarget) {
      this.exploreProjectsRetryTarget.hidden = true
    }
    if (this.hasLoadMoreTarget) {
      this.loadMoreTarget.style.display = 'none'
    }

    this._fetchExploreProjects()
  }

  async _fetchExploreProjects() {
    if (this.exploreLoading || !this.hasMoreExplore) {
      return
    }

    this.exploreLoading = true
    const generation = this.exploreGeneration || 0
    this._exploreAbortController?.abort()
    const abortController = typeof AbortController === 'function' ? new AbortController() : null
    this._exploreAbortController = abortController

    const isFirstPage = !this.exploreCursor
    const hasFilter = Boolean(this.tagValue || this.extensionValue)
    const category = this.exploreCategory || (hasFilter ? 'recent' : 'random')
    const params = new URLSearchParams({
      category,
      limit: '20',
      attributes:
        'id,name,author,screenshot,downloads,views,uploaded_string,retention_days,retention_expiry,private,not_for_kids',
    })
    if (this.tagValue) {
      params.set('tag', this.tagValue)
    }
    if (this.extensionValue) {
      params.set('extension', this.extensionValue)
    }
    if (this.exploreCursor) {
      params.set('cursor', this.exploreCursor)
    }

    const url = `${this.apiBaseUrlValue}/projects?${params.toString()}`

    try {
      const response = await fetch(url, {
        method: 'GET',
        credentials: 'same-origin',
        signal: abortController?.signal,
        headers: {
          Accept: 'application/json',
          'Accept-Language': new AcceptLanguage().get(),
        },
      })

      if (!response.ok) throw new Error(`HTTP ${response.status}`)

      const responseData = await response.json()
      if (generation !== (this.exploreGeneration || 0)) {
        return
      }
      const envelope = normalizeApiResponse(responseData)
      const projects = envelope.data || []

      const hasMore = envelope.has_more !== undefined ? envelope.has_more : projects.length >= 20
      const nextCursor =
        envelope.next_cursor || String(parseInt(this.exploreCursor || '0', 10) + projects.length)

      this._renderExploreProjects(projects, isFirstPage)
      this.hasMoreExplore = hasMore
      this.exploreCursor = nextCursor
      this._updateLoadMoreButton()
      if (isFirstPage) this.exploreProjectsRetryTarget.hidden = true
    } catch (error) {
      if (error?.name === 'AbortError' || generation !== (this.exploreGeneration || 0)) {
        return
      }
      console.error('Error fetching explore projects:', error)
      this._removeExploreSkeletons()
      if (isFirstPage) {
        if (this.hasExploreProjectsTarget) this.exploreProjectsTarget.replaceChildren()
        this.exploreProjectsRetryTarget.hidden = false
      }
      replaceSnackbar('#share-snackbar', this.translations.loadError, SnackbarDuration.error)
    } finally {
      if (this._exploreAbortController === abortController) {
        this._exploreAbortController = null
      }
      if (generation === (this.exploreGeneration || 0)) {
        this.exploreLoading = false
      }
    }
  }

  _renderMyProjects(projects, append = false) {
    if (this.hasMyProjectsHeaderTarget) {
      this.myProjectsHeaderTarget.textContent = this.translations.myProjects
    }

    const container = this.myProjectsTarget
    this._removeMyProjectsSkeletons()

    if (!append) {
      this._myProjectIds.clear()
      if (!projects || projects.length === 0) {
        container.innerHTML =
          '<p class="text-muted text-center py-4">' +
          escapeHtml(this.translations.noProjects) +
          '</p>'
        this.myProjectsLoaded = true
        return
      }

      container.innerHTML = ''
    }

    for (const project of projects) {
      if (this._myProjectIds.has(project.id)) continue
      this._myProjectIds.add(project.id)
      this._projectsMap[project.id] = project
      container.insertAdjacentHTML('beforeend', this._buildProjectCard(project, true))
    }

    this._bindCardEvents(container)
    this.myProjectsLoaded = true
  }

  _renderExploreProjects(projects, isFirstPage = false) {
    if (this.hasExploreProjectsHeaderTarget) {
      this.exploreProjectsHeaderTarget.textContent = this.translations.explore
    }

    const container = this.exploreProjectsTarget

    // Remove skeleton placeholders on first render
    this._removeExploreSkeletons()

    if (projects.length === 0 && isFirstPage) {
      container.innerHTML = `<p class="text-muted text-center py-4">${escapeHtml(this.translations.noExplore)}</p>`
      return
    }

    const cards = projects.map((project) => this._buildProjectCard(project, false)).join('')
    container.insertAdjacentHTML('beforeend', cards)
    this._bindCardEvents(container)
    for (const project of projects) {
      this._projectsMap[project.id] = project
    }
  }

  _buildProjectCard(project, isOwned) {
    const id = escapeAttr(String(project.id || ''))
    const name = escapeHtml(project.name || '')
    const author = escapeHtml(project.author || '')
    const downloads = parseInt(project.downloads, 10) || 0
    const views = parseInt(project.views, 10) || 0
    const uploadedString = escapeHtml(project.uploaded_string || '')
    const isPrivate = project.private || false
    const isNfk = project.not_for_kids || false
    const nfkStyle = !isOwned && isNfk ? ' style="filter: blur(10px)"' : ''

    const detailUrl = this.projectDetailPathValue.replace('__ID__', id)

    const transOpen = this.element.dataset.transOpen || 'Open'
    const transDownload = this.element.dataset.transDownload || 'Download'
    const transShare = this.element.dataset.transShare || 'Share'
    const transDelete = this.element.dataset.transDelete || 'Delete'
    const transReport = this.element.dataset.transReport || 'Report'
    const transMoreOptions = this.element.dataset.transMoreOptions || 'More options'

    // Compact one-line metadata with inline icons
    let meta =
      '<span class="projects-meta__item">' +
      '<i class="material-icons">file_download</i>' +
      String(downloads) +
      '</span>' +
      '<span class="projects-meta__item">' +
      '<i class="material-icons">visibility</i>' +
      String(views) +
      '</span>'

    if (uploadedString) {
      meta +=
        '<span class="projects-meta__item">' +
        '<i class="material-icons">calendar_today</i>' +
        uploadedString +
        '</span>'
    }

    if (project.retention_days !== undefined) {
      meta += this._buildRetentionMeta(project.retention_days, project.retention_expiry)
    }

    if (!isOwned && author) {
      meta +=
        '<span class="projects-meta__item">' +
        '<i class="material-icons">person</i>' +
        author +
        '</span>'
    }

    // Common menu items: Open, Download, Share
    let menuItems =
      '<a href="' +
      escapeAttr(detailUrl) +
      '" class="projects-list-item--dropdown-item">' +
      '<i class="material-icons">open_in_new</i>' +
      escapeHtml(transOpen) +
      '</a>' +
      '<a href="/api/projects/' +
      id +
      '/catrobat" download class="projects-list-item--dropdown-item">' +
      '<i class="material-icons">download</i>' +
      escapeHtml(transDownload) +
      '</a>' +
      '<button class="projects-list-item--dropdown-item" data-action="share" data-project-id="' +
      id +
      '">' +
      '<i class="material-icons">share</i>' +
      escapeHtml(transShare) +
      '</button>'

    if (isOwned) {
      const transSetPrivate = this.element.dataset.transSetPrivate || 'Set private'
      const transSetPublic = this.element.dataset.transSetPublic || 'Set public'
      const transMarkNfk = this.element.dataset.transMarkNotForKids || 'Mark as not safe for kids'
      const transMarkSafe = this.element.dataset.transMarkSafeForKids || 'Mark as safe for kids'
      menuItems +=
        '<div class="projects-list-item--dropdown-divider"></div>' +
        '<button class="projects-list-item--dropdown-item" data-action="toggle-visibility" data-project-id="' +
        id +
        '">' +
        '<i class="material-icons">' +
        (isPrivate ? 'lock_open' : 'lock') +
        '</i>' +
        '<span class="js-visibility-text">' +
        escapeHtml(isPrivate ? transSetPublic : transSetPrivate) +
        '</span>' +
        '</button>' +
        '<button class="projects-list-item--dropdown-item" data-action="toggle-nfk" data-project-id="' +
        id +
        '">' +
        '<i class="material-icons">' +
        (isNfk ? 'child_care' : 'no_stroller') +
        '</i>' +
        '<span class="js-nfk-text">' +
        escapeHtml(isNfk ? transMarkSafe : transMarkNfk) +
        '</span>' +
        '</button>' +
        '<div class="projects-list-item--dropdown-divider"></div>' +
        '<button class="projects-list-item--dropdown-item text-danger" data-action="delete" data-project-id="' +
        id +
        '">' +
        '<i class="material-icons">delete</i>' +
        escapeHtml(transDelete) +
        '</button>'
    } else {
      // Other users' projects: Report action
      menuItems +=
        '<button class="projects-list-item--dropdown-item text-danger" data-action="report" data-project-id="' +
        id +
        '">' +
        '<i class="material-icons">flag</i>' +
        escapeHtml(transReport) +
        '</button>'
    }

    const menuHtml =
      '<div class="projects-list-item--actions">' +
      '<button class="btn projects-list-item--menu-btn" type="button" aria-label="' +
      escapeAttr(transMoreOptions) +
      '" data-project-id="' +
      id +
      '">' +
      '<i class="material-icons" aria-hidden="true">more_vert</i>' +
      '</button>' +
      '<div class="projects-list-item--dropdown" style="display:none;">' +
      menuItems +
      '</div>' +
      '</div>'

    return (
      '<div class="projects-list-item-wrapper" data-project-id="' +
      id +
      '">' +
      '<a href="' +
      escapeAttr(detailUrl) +
      '" class="projects-list-item-link">' +
      '<span class="projects-list-item--image-wrap">' +
      buildPictureHTML(
        project.screenshot,
        'card',
        '/images/default/thumbnail-card@1x.webp',
        `class="projects-list-item--image" alt="" loading="lazy"${nfkStyle}`,
      ) +
      (isPrivate ? '<i class="material-icons projects-list-item--lock-badge">lock</i>' : '') +
      (isNfk
        ? '<i class="material-icons projects-list-item--lock-badge projects-list-item--nfk-badge">no_accounts</i>'
        : '') +
      '</span>' +
      '<div class="projects-list-item--content">' +
      '<h3 class="projects-list-item--name">' +
      name +
      '</h3>' +
      '<div class="projects-meta">' +
      meta +
      '</div>' +
      '</div>' +
      '</a>' +
      menuHtml +
      '</div>'
    )
  }

  _bindCardEvents(container) {
    // Toggle dropdown menus
    container.querySelectorAll('.projects-list-item--menu-btn').forEach((btn) => {
      if (btn.dataset.bound) return
      btn.dataset.bound = 'true'
      btn.addEventListener('click', (e) => {
        e.preventDefault()
        e.stopPropagation()
        const dropdown = btn.nextElementSibling
        const isOpen = dropdown.style.display !== 'none'
        this._closeDropdowns()
        dropdown.style.display = isOpen ? 'none' : 'block'
        btn.setAttribute('aria-expanded', String(!isOpen))
      })
    })

    // Share action
    container.querySelectorAll('[data-action="share"]').forEach((btn) => {
      if (btn.dataset.bound) return
      btn.dataset.bound = 'true'
      btn.addEventListener('click', (e) => {
        e.preventDefault()
        e.stopPropagation()
        const url = `${window.location.origin}/app/project/${encodeURIComponent(btn.dataset.projectId)}`
        this._closeDropdowns()
        shareOrCopy(url, () => {
          import('../../Layout/Snackbar').then(({ showSnackbar }) => {
            showSnackbar(
              '#share-snackbar',
              this.element.dataset.transShareSuccess || 'Link copied!',
            )
          })
        })
      })
    })

    // Delete action
    container.querySelectorAll('[data-action="delete"]').forEach((btn) => {
      if (btn.dataset.bound) return
      btn.dataset.bound = 'true'
      btn.addEventListener('click', async (e) => {
        e.preventDefault()
        e.stopPropagation()
        btn.closest('.projects-list-item--dropdown').style.display = 'none'
        const projectId = btn.dataset.projectId
        const { default: Swal } = await import('sweetalert2')
        const result = await Swal.fire({
          title: this.element.dataset.transAreYouSure || 'Are you sure?',
          icon: 'warning',
          showCancelButton: true,
          confirmButtonText: this.element.dataset.transDeleteConfirm || 'Delete',
          cancelButtonText: this.element.dataset.transCancel || 'Cancel',
          customClass: { confirmButton: 'btn btn-danger', cancelButton: 'btn btn-outline-primary' },
          buttonsStyling: false,
        })
        if (result.isConfirmed) {
          try {
            const delResp = await fetch(
              `${this.apiBaseUrlValue}/projects/${encodeURIComponent(projectId)}`,
              {
                method: 'DELETE',
                credentials: 'same-origin',
              },
            )
            if (delResp.ok) {
              const wrapper = container.querySelector(
                `.projects-list-item-wrapper[data-project-id="${CSS.escape(projectId)}"]`,
              )
              if (wrapper) wrapper.remove()
              this._myProjectIds?.delete(projectId)
              delete this._projectsMap?.[projectId]
              if (
                this.hasMyProjectsTarget &&
                container === this.myProjectsTarget &&
                container.children.length === 0 &&
                !this.hasMoreMyProjects
              ) {
                container.innerHTML =
                  '<p class="text-muted text-center py-4">' +
                  escapeHtml(this.translations.noProjects) +
                  '</p>'
              }
              return
            }
            if (delResp.status === 403) {
              const { handleAccountState403 } = await import(
                '../../Security/AccountStateErrorHandler'
              )
              await handleAccountState403(delResp, {}, this.element.dataset.transDeleteError)
              return
            }
          } catch (error) {
            console.error('Failed to delete project:', error)
          }

          const { showSnackbar, SnackbarDuration } = await import('../../Layout/Snackbar')
          showSnackbar(
            '#share-snackbar',
            this.element.dataset.transDeleteError || 'Failed to delete project.',
            SnackbarDuration.error,
          )
        }
      })
    })

    // Report action
    container.querySelectorAll('[data-action="report"]').forEach((btn) => {
      if (btn.dataset.bound) return
      btn.dataset.bound = 'true'
      btn.addEventListener('click', async (e) => {
        e.preventDefault()
        e.stopPropagation()
        btn.closest('.projects-list-item--dropdown').style.display = 'none'
        const projectId = btn.dataset.projectId

        const { showReportDialog, reportDialogTexts } = await import(
          '../../Moderation/ReportDialog'
        )
        showReportDialog({
          contentType: 'project',
          contentId: projectId,
          apiUrl: `${this.apiBaseUrlValue}/projects/${encodeURIComponent(projectId)}/report`,
          loginUrl: this.loginPathValue,
          isLoggedIn: this.isLoggedInValue,
          translations: {
            title: this.element.dataset.transReportTitle || 'Report',
            submit: this.element.dataset.transReportSubmit || 'Submit',
            cancel: this.element.dataset.transReportCancel || 'Cancel',
            success: this.element.dataset.transReportSuccess || 'Report submitted',
            error: this.element.dataset.transReportError || 'Error submitting report',
            duplicate: this.element.dataset.transReportDuplicate || 'Already reported',
            trustTooLow: this.element.dataset.transReportTrustTooLow || 'Trust too low',
            unverified: this.element.dataset.transReportUnverified || 'Email verification required',
            suspended: this.element.dataset.transReportSuspended || 'Account suspended',
            rateLimited: this.element.dataset.transReportRateLimited || 'Too many reports',
            notePlaceholder:
              this.element.dataset.transReportPlaceholder || 'Please describe the issue...',
            ...reportDialogTexts(this.element.dataset),
          },
        })
      })
    })

    // Toggle visibility action
    container.querySelectorAll('[data-action="toggle-visibility"]').forEach((btn) => {
      if (btn.dataset.bound) return
      btn.dataset.bound = 'true'
      btn.addEventListener('click', async (e) => {
        e.preventDefault()
        e.stopPropagation()
        btn.closest('.projects-list-item--dropdown').style.display = 'none'
        const wrapper = btn.closest('.projects-list-item-wrapper')
        const projectId = btn.dataset.projectId
        const project = this._findProject(projectId)
        const currentlyPrivate = project?.private || false
        const transConfirm = this.element.dataset.transConfirm || 'Confirm'
        const transCancel = this.element.dataset.transCancel || 'Cancel'
        const { default: Swal } = await import('sweetalert2')
        const result = await Swal.fire({
          title: currentlyPrivate
            ? this.element.dataset.transConfirmPublic || 'Set project public?'
            : this.element.dataset.transConfirmPrivate || 'Set project private?',
          icon: 'question',
          showCancelButton: true,
          confirmButtonText: transConfirm,
          cancelButtonText: transCancel,
          customClass: {
            confirmButton: 'btn btn-primary',
            cancelButton: 'btn btn-outline-primary',
          },
          buttonsStyling: false,
        })
        if (result.isConfirmed) {
          const { default: ProjectApi } = await import('../../Api/ProjectApi')
          const api = new ProjectApi()
          api.updateProject(projectId, { private: !currentlyPrivate }, () => {
            if (project) project.private = !currentlyPrivate
            // Update button text/icon
            const visIcon = btn.querySelector('.material-icons')
            const visText = btn.querySelector('.js-visibility-text')
            if (visIcon) visIcon.textContent = !currentlyPrivate ? 'lock_open' : 'lock'
            if (visText) {
              visText.textContent = !currentlyPrivate
                ? this.element.dataset.transSetPublic || 'Set public'
                : this.element.dataset.transSetPrivate || 'Set private'
            }
            // Update lock badge
            // The not-for-kids badge shares the lock badge's class
            const lockBadge = wrapper?.querySelector(
              '.projects-list-item--lock-badge:not(.projects-list-item--nfk-badge)',
            )
            if (!currentlyPrivate) {
              if (!lockBadge) {
                const imgWrap = wrapper?.querySelector('.projects-list-item--image-wrap')
                if (imgWrap) {
                  const icon = document.createElement('i')
                  icon.className = 'material-icons projects-list-item--lock-badge'
                  icon.textContent = 'lock'
                  imgWrap.appendChild(icon)
                }
              }
            } else if (lockBadge) {
              lockBadge.remove()
            }
          })
        }
      })
    })

    // Toggle not-for-kids action
    container.querySelectorAll('[data-action="toggle-nfk"]').forEach((btn) => {
      if (btn.dataset.bound) return
      btn.dataset.bound = 'true'
      btn.addEventListener('click', async (e) => {
        e.preventDefault()
        e.stopPropagation()
        btn.closest('.projects-list-item--dropdown').style.display = 'none'
        const wrapper = btn.closest('.projects-list-item-wrapper')
        const projectId = btn.dataset.projectId
        const project = this._findProject(projectId)
        const currentNfk = project?.not_for_kids || 0
        if (currentNfk === 2) {
          // A moderator's mark: the API ignores the change, so don't pretend it worked.
          const { showSnackbar, SnackbarDuration } = await import('../../Layout/Snackbar')
          showSnackbar(
            '#share-snackbar',
            this.element.dataset.transNfkModeratorLocked || 'Locked by moderator',
            SnackbarDuration.error,
          )
          return
        }
        const newValue = currentNfk === 0
        const transConfirm = this.element.dataset.transConfirm || 'Confirm'
        const transCancel = this.element.dataset.transCancel || 'Cancel'
        const { default: Swal } = await import('sweetalert2')
        const result = await Swal.fire({
          title: newValue
            ? this.element.dataset.transMarkNfkConfirm || 'Mark as not safe for kids?'
            : this.element.dataset.transUnmarkNfkConfirm || 'Remove not-for-kids mark?',
          icon: 'warning',
          showCancelButton: true,
          confirmButtonText: transConfirm,
          cancelButtonText: transCancel,
          customClass: {
            confirmButton: 'btn btn-primary',
            cancelButton: 'btn btn-outline-primary',
          },
          buttonsStyling: false,
        })
        if (result.isConfirmed) {
          const { default: ProjectApi } = await import('../../Api/ProjectApi')
          const api = new ProjectApi()
          api.updateProject(projectId, { not_for_kids: newValue }, () => {
            if (project) project.not_for_kids = newValue ? 1 : 0
            // Update button text/icon
            const nfkIcon = btn.querySelector('.material-icons')
            const nfkText = btn.querySelector('.js-nfk-text')
            if (nfkIcon) nfkIcon.textContent = newValue ? 'child_care' : 'no_stroller'
            if (nfkText) {
              nfkText.textContent = newValue
                ? this.element.dataset.transMarkSafeForKids || 'Mark as safe for kids'
                : this.element.dataset.transMarkNotForKids || 'Mark as not safe for kids'
            }
            // Update nfk badge on thumbnail
            const nfkBadge = wrapper?.querySelector('.projects-list-item--nfk-badge')
            if (newValue && !nfkBadge) {
              const imgWrap = wrapper?.querySelector('.projects-list-item--image-wrap')
              if (imgWrap) {
                const badge = document.createElement('i')
                badge.className =
                  'material-icons projects-list-item--lock-badge projects-list-item--nfk-badge'
                badge.textContent = 'no_accounts'
                imgWrap.appendChild(badge)
              }
            } else if (!newValue && nfkBadge) {
              nfkBadge.remove()
            }
          })
        }
      })
    })

    // Close dropdown on outside click (bind once per container)
    if (!container.dataset.outsideClickBound) {
      container.dataset.outsideClickBound = 'true'
      document.addEventListener('click', () => {
        container.querySelectorAll('.projects-list-item--dropdown').forEach((d) => {
          d.style.display = 'none'
        })
      })
    }
  }

  _removeMyProjectsSkeletons() {
    if (this.hasMyProjectsTarget) {
      this.myProjectsTarget.querySelectorAll('.projects-browse-skeleton').forEach((el) => {
        el.remove()
      })
    }
  }

  _findProject(id) {
    return this._projectsMap[id] || null
  }

  _removeExploreSkeletons() {
    if (!this.exploreSkeletonsRemoved && this.hasExploreProjectsTarget) {
      this.exploreProjectsTarget.querySelectorAll('.projects-browse-skeleton').forEach((el) => {
        el.remove()
      })
      this.exploreSkeletonsRemoved = true
    }
  }

  _updateLoadMoreButton() {
    if (this.hasLoadMoreTarget) {
      this.loadMoreTarget.style.display = this.hasMoreExplore ? '' : 'none'
    }
  }

  _updateMyProjectsLoadMoreButton() {
    if (this.hasMyProjectsLoadMoreTarget) {
      this.myProjectsLoadMoreTarget.style.display = this.hasMoreMyProjects ? '' : 'none'
    }
  }

  _buildRetentionMeta(retentionDays, retentionExpiry) {
    const ds = this.element.dataset
    const tooltip = escapeAttr(
      retentionDays === -1
        ? ds.transRetentionTooltipProtected ||
            'This project is protected and will not be automatically deleted.'
        : ds.transRetentionTooltip ||
            'Projects are automatically removed after a period of inactivity.',
    )
    const infoBtn =
      '<span class="retention-info-wrap" onclick="event.preventDefault();event.stopPropagation()">' +
      '<span class="material-icons retention-info-icon">info_outline</span>' +
      '<span class="retention-tooltip">' +
      tooltip +
      '</span>' +
      '</span>'

    if (retentionDays === -1) {
      return (
        '<span class="projects-meta__item projects-meta__item--retention projects-meta__item--protected">' +
        '<i class="material-icons">verified</i>' +
        escapeHtml(ds.transRetentionProtected || 'Protected') +
        infoBtn +
        '</span>'
      )
    }

    let daysLeft = 0
    if (retentionExpiry) {
      daysLeft = Math.max(0, Math.ceil((new Date(retentionExpiry) - Date.now()) / 86400000))
    }

    let icon = 'schedule'
    let cssModifier = ''
    if (daysLeft <= 7) {
      icon = 'warning'
      cssModifier = ' projects-meta__item--critical'
    } else if (daysLeft <= 30) {
      icon = 'hourglass_bottom'
      cssModifier = ' projects-meta__item--warning'
    }

    const label =
      daysLeft === 1
        ? ds.transRetentionDay || '1 day left'
        : (ds.transRetentionDays || '%days% days left').replace('%days%', String(daysLeft))

    return (
      '<span class="projects-meta__item projects-meta__item--retention' +
      cssModifier +
      '">' +
      '<i class="material-icons">' +
      icon +
      '</i>' +
      escapeHtml(label) +
      infoBtn +
      '</span>'
    )
  }
}
