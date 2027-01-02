import { Controller } from '@hotwired/stimulus'
import { shareOrCopy } from '../../Components/ClipboardHelper'
import { escapeAttr, escapeHtml } from '../../Components/HtmlEscape'
import { buildPictureHTML } from '../../Layout/ImageVariants'
import { SnackbarDuration, showSnackbar } from '../../Layout/Snackbar'
import { handleStudio403 } from '../../Studio/AccountStateRefusal.js'
import { studioPageUrl } from '../../Studio/StudioPageUrl.js'

// The API takes at most this many projects in one request (StudioBatchAddProjectsRequest).
const BATCH_ADD_LIMIT = 50

/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static values = {
    projectsUrl: String,
    addProjectUrl: String,
    batchAddProjectsUrl: String,
    removeProjectUrl: String,
    userRole: String,
    userId: String,
  }

  static targets = ['container', 'loadMore', 'noProjects', 'description']

  cursor = null
  hasMore = false
  loading = false
  generation = 0

  connect() {
    this._boundContainerClick = this._handleContainerClick.bind(this)
    this._boundOutsideClick = (e) => {
      if (!this.element.contains(e.target)) {
        this._closeAllDropdowns()
      }
    }
    this.loadProjects()
    this.element.addEventListener('click', this._boundContainerClick)
    document.addEventListener('click', this._boundOutsideClick)
  }

  // When userRole value is updated dynamically (e.g., from StudioDetailPage.js after API),
  // show/hide pre-rendered remove buttons
  userRoleValueChanged() {
    this.containerTarget.querySelectorAll('.js-remove-action').forEach((el) => {
      const { authorId } = el.closest('.projects-list-item-wrapper').dataset
      el.style.display = this._canRemove(authorId) ? '' : 'none'
    })
  }

  disconnect() {
    this.element.removeEventListener('click', this._boundContainerClick)
    document.removeEventListener('click', this._boundOutsideClick)
  }

  reloadProjects() {
    ++this.generation
    this.containerTarget.innerHTML = ''
    this.cursor = null
    this.loading = false
    return this.loadProjects()
  }

  async loadProjects() {
    if (this.loading) {
      return
    }

    this.loading = true
    const generation = this.generation
    const loadMoreButton = this.loadMoreTarget.querySelector('button')
    if (loadMoreButton) {
      loadMoreButton.disabled = true
    }

    const url = new URL(this.projectsUrlValue, window.location.origin)
    url.searchParams.set('limit', '20')
    if (this.cursor) {
      url.searchParams.set('cursor', this.cursor)
    }

    try {
      const response = await fetch(url, { credentials: 'same-origin' })
      if (generation !== this.generation || !response.ok) {
        return
      }

      const data = await response.json()
      if (generation !== this.generation) {
        return
      }
      this.hasMore = data.has_more
      this.cursor = data.next_cursor

      if (data.data && data.data.length > 0) {
        this.noProjectsTarget.style.display = 'none'
        data.data.forEach((project) => {
          this.renderProject(project)
        })
      } else if (!this.cursor) {
        this.noProjectsTarget.style.display = this.containerTarget.querySelector(
          '.projects-list-item-wrapper:not(.js-skeleton)',
        )
          ? 'none'
          : 'block'
      }

      this.loadMoreTarget.style.display = this.hasMore ? 'block' : 'none'
    } catch (e) {
      if (generation === this.generation) {
        console.error('Failed to load projects:', e)
      }
    } finally {
      if (generation === this.generation) {
        this.loading = false
        if (loadMoreButton) {
          loadMoreButton.disabled = false
        }
        this._clearSkeletons()
      }
    }
  }

  // Same rule as the API: studio admins, and the owner of the project (member or not)
  _canRemove(authorId) {
    return this.userRoleValue === 'admin' || (!!authorId && authorId === this.userIdValue)
  }

  renderProject(project) {
    const canRemove = this._canRemove(project.author_id)
    const id = escapeAttr(String(project.id))
    const name = escapeHtml(project.name || '')
    const author = escapeHtml(project.author || project.added_by || '')
    const isPrivate = project.private || false
    const isNfk = project.not_for_kids || false

    const projectUrl = escapeAttr(studioPageUrl(`/project/${project.id}`))

    const transOpen = this.element.dataset.transOpenProject || 'Open project'
    const transDownload = this.element.dataset.transDownload || 'Download'
    const transShare = this.element.dataset.transShare || 'Share'
    const transRemove = this.element.dataset.transRemoveFromStudio || 'Remove from studio'

    // Menu: Open, Download, Share + Remove (hidden until role confirmed)
    const removeDisplay = canRemove ? '' : 'display:none;'
    const menuItems =
      '<a href="' +
      projectUrl +
      '" class="projects-list-item--dropdown-item" data-menu-action="open" data-project-id="' +
      id +
      '">' +
      '<i class="material-icons">open_in_new</i>' +
      escapeHtml(transOpen) +
      '</a>' +
      '<a href="/api/projects/' +
      id +
      '/catrobat" download class="projects-list-item--dropdown-item" data-menu-action="download" data-project-id="' +
      id +
      '">' +
      '<i class="material-icons">download</i>' +
      escapeHtml(transDownload) +
      '</a>' +
      '<button class="projects-list-item--dropdown-item" data-menu-action="share" data-project-id="' +
      id +
      '">' +
      '<i class="material-icons">share</i>' +
      escapeHtml(transShare) +
      '</button>' +
      '<div class="projects-list-item--dropdown-divider js-remove-action" style="' +
      removeDisplay +
      '"></div>' +
      '<button class="projects-list-item--dropdown-item text-danger js-remove-action" style="' +
      removeDisplay +
      '" data-menu-action="remove" data-project-id="' +
      id +
      '">' +
      '<i class="material-icons">delete</i>' +
      escapeHtml(transRemove) +
      '</button>'

    // Meta: downloads, views, upload date, author (same layout as browse page)
    const downloads = parseInt(project.downloads, 10) || 0
    const views = parseInt(project.views, 10) || 0
    const uploadedString = escapeHtml(project.uploaded_string || '')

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

    if (project.author_id) {
      meta += `<span class="projects-meta__item"><i class="material-icons">person</i>${author}`
    } else if (author) {
      meta +=
        '<span class="projects-meta__item"><i class="material-icons">person</i>' +
        author +
        '</span>'
    }

    // Card HTML — same structure as browse_controller._buildProjectCard
    const wrapper = document.createElement('div')
    wrapper.className = 'projects-list-item-wrapper'
    wrapper.dataset.projectId = project.id
    wrapper.dataset.authorId = project.author_id || ''
    wrapper.innerHTML =
      '<a href="' +
      projectUrl +
      '" class="projects-list-item-link">' +
      '<span class="projects-list-item--image-wrap">' +
      buildPictureHTML(
        project.screenshot,
        'card',
        '/images/default/screenshot-card@1x.webp',
        'class="projects-list-item--image" alt="' +
          escapeAttr(project.name || '') +
          '" width="360" height="360" loading="lazy"' +
          (isNfk ? ' style="filter: blur(10px)"' : ''),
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
      '<div class="projects-list-item--actions">' +
      '<button class="btn projects-list-item--menu-btn" type="button" aria-label="Options" data-project-id="' +
      id +
      '">' +
      '<i class="material-icons">more_vert</i>' +
      '</button>' +
      '<div class="projects-list-item--dropdown" style="display:none;">' +
      menuItems +
      '</div>' +
      '</div>'
    this.containerTarget.appendChild(wrapper)
  }

  loadMore() {
    if (this.hasMore) {
      this.loadProjects()
    }
  }

  _clearSkeletons() {
    this.containerTarget.querySelectorAll('.js-skeleton').forEach((el) => {
      el.remove()
    })
  }

  _handleContainerClick(event) {
    const menuBtn = event.target.closest('.projects-list-item--menu-btn')
    if (menuBtn) {
      event.preventDefault()
      event.stopPropagation()
      this._toggleDropdown(menuBtn)
      return
    }

    const menuItem = event.target.closest('[data-menu-action]')
    if (menuItem) {
      const dropdown = menuItem.closest('.projects-list-item--dropdown')
      if (dropdown) {
        dropdown.style.display = 'none'
      }
      this._handleMenuAction(menuItem)
      return
    }

    // Close all dropdowns on outside click
    this._closeAllDropdowns()
  }

  _toggleDropdown(button) {
    const dropdown = button.nextElementSibling
    const isOpen = dropdown.style.display !== 'none'
    this._closeAllDropdowns()
    if (!isOpen) {
      dropdown.style.display = 'block'
      // Open upward if dropdown would be clipped by viewport bottom
      const rect = dropdown.getBoundingClientRect()
      if (rect.bottom > window.innerHeight) {
        dropdown.classList.add('dropdown-up')
      } else {
        dropdown.classList.remove('dropdown-up')
      }
    } else {
      dropdown.style.display = 'none'
    }
  }

  _closeAllDropdowns() {
    this.element.querySelectorAll('.projects-list-item--dropdown').forEach((d) => {
      d.style.display = 'none'
    })
  }

  _handleMenuAction(item) {
    const action = item.dataset.menuAction
    const projectId = item.dataset.projectId

    switch (action) {
      case 'share':
        this._shareProject(projectId)
        break
      case 'remove':
        this.confirmRemoveProject(projectId)
        break
      // 'open' and 'download' are <a> tags — they navigate natively
    }
  }

  _shareProject(projectId) {
    const projectUrl = window.location.origin + studioPageUrl(`/project/${projectId}`)
    const msg = this.element.dataset.transShareSuccess || 'Link copied!'
    shareOrCopy(projectUrl, () => showSnackbar('#share-snackbar', msg))
  }

  async confirmRemoveProject(projectId) {
    const { default: Swal } = await import('sweetalert2')
    const result = await Swal.fire({
      title: this.element.dataset.transRemoveFromStudioTitle || 'Remove project from studio?',
      text:
        this.element.dataset.transRemoveFromStudioText ||
        'You can add it again later if you change your mind.',
      icon: 'warning',
      showCancelButton: true,
      allowOutsideClick: false,
      customClass: {
        confirmButton: 'btn btn-primary',
        cancelButton: 'btn btn-outline-primary',
      },
      buttonsStyling: false,
      confirmButtonText: this.element.dataset.transRemoveFromStudio || 'Remove from studio',
      cancelButtonText: this.element.dataset.transCancel || 'Cancel',
    })

    if (result.isConfirmed) {
      await this.removeProject(projectId)
    }
  }

  async openAddProjectModal() {
    if (this._openingAddProjectModal) return
    this._openingAddProjectModal = true
    try {
      const { default: Swal } = await import('sweetalert2')
      // Derive base from projectsUrl (e.g., "/index_test.php/api/studios/1/projects" -> "/index_test.php/api/studios/1")
      const studioBase = this.projectsUrlValue.replace(/\/projects$/, '')
      const url = `${studioBase}/user-projects`
      const response = await fetch(url, { credentials: 'same-origin' })
      if (!response.ok) {
        showSnackbar(
          '#share-snackbar',
          this.element.dataset.transAddError || 'Failed to add projects.',
          SnackbarDuration.error,
        )
        return
      }

      const data = await response.json()
      const available = data.projects.filter((p) => !p.in_studio)

      if (available.length === 0) {
        const emptyMsg =
          this.element.dataset.transNoProjectsEmptyState ||
          "You don't have any projects to add yet. Create a project in Pocket Code first!"

        await Swal.fire({
          title: this.element.dataset.transAddProject || 'Add Projects',
          html: `<div class="text-center py-3">
            <span class="material-icons" style="font-size: 48px; color: #9e9e9e;">inventory_2</span>
            <p class="mt-3 mb-0">${escapeHtml(emptyMsg)}</p>
          </div>`,
          customClass: {
            confirmButton: 'btn btn-primary',
          },
          buttonsStyling: false,
          confirmButtonText: 'OK',
          showCancelButton: false,
        })
        return
      }

      const defaultScreenshot = '/images/default/screenshot-card@1x.webp'
      let html =
        '<div class="studio-add-project-list" style="max-height: 400px; overflow-y: auto;">'
      available.forEach((p) => {
        html += `<label class="studio-add-project-item" for="add-project-${escapeAttr(String(p.id))}"
          style="display: flex; align-items: center; gap: 12px; padding: 8px 12px; margin: 0; cursor: pointer; transition: background-color 0.15s;">
          <input class="form-check-input mt-0" type="checkbox" value="${escapeAttr(String(p.id))}" id="add-project-${escapeAttr(String(p.id))}"
            style="flex-shrink: 0;">
          ${buildPictureHTML(p.screenshot, 'card', defaultScreenshot, 'alt="" width="40" height="40" style="border-radius: 4px; object-fit: cover; flex-shrink: 0;"')}
          <span style="flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; text-align: left;">
            ${escapeHtml(p.name)}
          </span>
        </label>`
      })
      html += '</div>'

      const addSelectedText = this.element.dataset.transAddSelected || 'Add Selected'

      const result = await Swal.fire({
        title: this.element.dataset.transAddProject || 'Add Projects',
        html: html,
        showCancelButton: true,
        customClass: {
          confirmButton: 'btn btn-primary',
          cancelButton: 'btn btn-outline-primary',
        },
        buttonsStyling: false,
        confirmButtonText: addSelectedText,
        cancelButtonText: this.element.dataset.transCancel || 'Cancel',
        didOpen: () => {
          const container = Swal.getHtmlContainer()
          if (container) {
            container.addEventListener('change', (e) => {
              if (e.target.matches('.form-check-input')) {
                const item = e.target.closest('.studio-add-project-item')
                item?.classList.toggle('studio-add-project-item--selected', e.target.checked)
              }
            })
          }
        },
        preConfirm: () => {
          const checked = document.querySelectorAll('.studio-add-project-list input:checked')
          return Array.from(checked).map((c) => c.value)
        },
      })

      if (result.isConfirmed && result.value.length > 0) {
        await this.batchAddProjects(result.value)
        this.reloadProjects()
      }
    } catch (e) {
      console.error('Failed to open add project modal:', e)
      showSnackbar(
        '#share-snackbar',
        this.element.dataset.transAddError || 'Failed to add projects.',
        SnackbarDuration.error,
      )
    } finally {
      this._openingAddProjectModal = false
    }
  }

  async batchAddProjects(projectIds) {
    const url = this.batchAddProjectsUrlValue
    try {
      for (let start = 0; start < projectIds.length; start += BATCH_ADD_LIMIT) {
        const response = await fetch(url, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ project_ids: projectIds.slice(start, start + BATCH_ADD_LIMIT) }),
        })
        if (response.status === 403) {
          await handleStudio403(
            response,
            this.element.dataset.transAddError || 'Failed to add projects.',
          )
          return
        }
        if (!response.ok) {
          showSnackbar(
            '#share-snackbar',
            this.element.dataset.transAddError || 'Failed to add projects.',
            SnackbarDuration.error,
          )
          return
        }
        const data = await response.json()
        this.updateCount(data.added.length)
        if (Array.isArray(data.failed) && data.failed.length > 0) {
          showSnackbar(
            '#share-snackbar',
            this.element.dataset.transAddError || 'Failed to add projects.',
            SnackbarDuration.error,
          )
        }
      }
    } catch (e) {
      console.error('Failed to batch add projects:', e)
      showSnackbar(
        '#share-snackbar',
        this.element.dataset.transAddError || 'Failed to add projects.',
        SnackbarDuration.error,
      )
    }
  }

  async removeProject(projectId) {
    if (this._isRemoving) return
    this._isRemoving = true
    const url = this.removeProjectUrlValue.replace('__PROJECT_ID__', encodeURIComponent(projectId))
    try {
      const response = await fetch(url, {
        method: 'DELETE',
        credentials: 'same-origin',
      })
      if (response.ok) {
        const card = this.containerTarget.querySelector(
          `[data-project-id="${CSS.escape(projectId)}"]`,
        )
        if (card) {
          card.remove()
        }
        this.updateCount(-1)
        if (
          this.hasNoProjectsTarget &&
          this.containerTarget.children.length === 0 &&
          !this.hasMore
        ) {
          this.noProjectsTarget.style.display = 'block'
        }
      } else if (response.status === 403) {
        await handleStudio403(
          response,
          this.element.dataset.transRemoveError || 'Failed to remove project.',
        )
      } else {
        showSnackbar(
          '#share-snackbar',
          this.element.dataset.transRemoveError || 'Failed to remove project.',
          SnackbarDuration.error,
        )
      }
    } catch (e) {
      console.error('Failed to remove project:', e)
      showSnackbar(
        '#share-snackbar',
        this.element.dataset.transRemoveError || 'Failed to remove project.',
        SnackbarDuration.error,
      )
    } finally {
      this._isRemoving = false
    }
  }

  updateCount(delta = 0) {
    // The tab belongs to the header, outside this controller's projects-pane scope.
    const count = document.getElementById('projects-count')
    if (count) {
      const current = parseInt(count.textContent.replace(/[()]/g, ''), 10) || 0
      count.textContent = `(${Math.max(0, current + delta)})`
    }
  }
}
