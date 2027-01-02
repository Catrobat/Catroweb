import './OverviewPage.css'

import { getHorizontalScrollPosition, scrollTowardsEnd } from '../Components/HorizontalScroll'
import { createPictureElement } from '../Layout/ImageVariants'
import { showTopBarDefault, showTopBarDownload } from '../Layout/TopBar'
import { getFileTypeFilter } from './FileTypeFilter'

const overviewContainer = document.querySelector('.js-media-library-overview')

if (overviewContainer) {
  const apiUrl = overviewContainer.dataset.pathMediaLibraryApi
  const mediaAssetsApi = overviewContainer.dataset.pathMediaAssetsApi
  const categoryWebUrl = overviewContainer.dataset.pathMediaCategoryWeb
  const translations = JSON.parse(overviewContainer.dataset.translations)

  const limit = 10
  const assetsPerCategory = 8
  let categoriesNextCursor = null
  let isLoadingCategories = false
  let categoriesHasMore = true
  let categoriesLoadFailed = false
  const searchQuery = new URLSearchParams(window.location.search).get('search')
  const fileType = getFileTypeFilter()

  const downloadList = []

  const loadingSpinner = document.getElementById('loading-spinner')
  const categoriesContainer = document.getElementById('categories-container')
  const paginationContainer = document.getElementById('pagination-container')
  const noCategoriesAlert = document.getElementById('no-categories')
  const loadErrorAlert = document.getElementById('load-error')

  const categoryStates = new Map()

  if (paginationContainer) {
    paginationContainer.style.display = 'none'
  }

  setupDownloadActions()
  window.addEventListener('scroll', loadMoreCategoriesIfNearEnd)
  setupRetry()

  const skeletonCategories = document.getElementById('skeleton-categories')

  function removeSkeletons() {
    if (skeletonCategories) {
      skeletonCategories.remove()
    }
  }

  function showLoading(append = false) {
    if (append) {
      loadingSpinner.style.display = 'block'
    }
    paginationContainer.style.display = 'none'
    if (!append) {
      categoriesContainer.style.display = 'none'
    }
  }

  function hideLoading() {
    loadingSpinner.style.display = 'none'
  }

  // An error answer (e.g. 429 or 500) is no empty page, even when it carries a JSON body
  function readJson(response) {
    if (!response.ok) {
      throw new Error(`Unexpected response status ${response.status}`)
    }
    return response.json()
  }

  function loadCategories(cursor = null, append = false) {
    if (isLoadingCategories) {
      return
    }
    isLoadingCategories = true
    showLoading(append)
    categoriesLoadFailed = false
    loadErrorAlert.style.display = 'none'

    let url = `${apiUrl}?limit=${limit}&assets_per_category=${assetsPerCategory}`
    if (cursor) {
      url += `&cursor=${encodeURIComponent(cursor)}`
    }
    if (searchQuery) {
      url += `&search=${encodeURIComponent(searchQuery)}`
    }
    if (fileType) {
      url += `&file_type=${fileType}`
    }

    fetch(url)
      .then(readJson)
      .then((data) => {
        hideLoading()
        removeSkeletons()

        const categories = data.data || []
        if (categories.length > 0) {
          // Visible first: rows are measured while rendering, and a hidden one is 0 wide
          categoriesContainer.style.display = 'block'
          renderCategories(categories, append)
          categoriesNextCursor = data.next_cursor || null
          categoriesHasMore = data.has_more ?? categories.length === limit
        } else {
          if (searchQuery) {
            noCategoriesAlert.textContent = translations.no_results
          }
          noCategoriesAlert.style.display = 'block'
          categoriesHasMore = false
        }
      })
      .catch((error) => {
        console.error('Error loading media library overview', error)
        hideLoading()
        removeSkeletons()
        categoriesLoadFailed = true
        loadErrorAlert.style.display = 'block'
      })
      .finally(() => {
        isLoadingCategories = false
        // A short page cannot trigger a scroll event.
        loadMoreCategoriesIfNearEnd()
      })
  }

  function renderCategories(categories, append = false) {
    if (!append) {
      categoriesContainer.innerHTML = ''
      categoryStates.clear()
      noCategoriesAlert.style.display = 'none'
    }

    categories.forEach((category) => {
      const categorySection = document.createElement('div')
      categorySection.classList.add('category-section', 'mb-5')
      // In the page from the start, for the same reason
      categoriesContainer.appendChild(categorySection)

      // Category header
      const header = document.createElement('div')
      header.classList.add('d-flex', 'justify-content-between', 'align-items-center', 'mb-3')

      const headerLeft = document.createElement('div')
      const title = document.createElement('h2')
      title.classList.add('mb-0')
      title.textContent = category.name
      headerLeft.appendChild(title)

      if (category.description) {
        const description = document.createElement('p')
        description.classList.add('text-muted', 'mb-0', 'small')
        description.textContent = category.description
        headerLeft.appendChild(description)
      }

      const headerRight = document.createElement('div')
      const assetsCount = document.createElement('span')
      assetsCount.classList.add('badge', 'bg-secondary')
      assetsCount.textContent = `${category.assets_count} ${translations.assets_count}`
      headerRight.appendChild(assetsCount)

      header.appendChild(headerLeft)
      header.appendChild(headerRight)

      categorySection.appendChild(header)

      // Assets grid
      if (category.preview_assets && category.preview_assets.length > 0) {
        const assetsWrapper = document.createElement('div')
        assetsWrapper.classList.add('media-assets-wrapper')

        const assetsGrid = document.createElement('div')
        assetsGrid.classList.add('media-assets-row', 'mb-3')
        assetsGrid.dataset.categoryId = category.id

        const chevrons = document.createElement('div')
        chevrons.classList.add('media-assets-chevrons')

        const leftChevron = document.createElement('button')
        leftChevron.type = 'button'
        leftChevron.classList.add(
          'media-assets-chevron',
          'media-assets-chevron--left',
          'material-icons',
        )
        leftChevron.textContent = 'chevron_left'

        const rightChevron = document.createElement('button')
        rightChevron.type = 'button'
        rightChevron.classList.add(
          'media-assets-chevron',
          'media-assets-chevron--right',
          'material-icons',
        )
        rightChevron.textContent = 'chevron_right'

        chevrons.appendChild(leftChevron)
        chevrons.appendChild(rightChevron)

        // Compute initial keyset cursor from the last preview asset
        const lastPreview =
          category.preview_assets.length > 0
            ? category.preview_assets[category.preview_assets.length - 1]
            : null
        const initialCursor =
          lastPreview?.created_at && lastPreview.id
            ? btoa(`${lastPreview.created_at}|${lastPreview.id}`)
            : null

        const state = {
          nextCursor: initialCursor,
          total: category.assets_count,
          // The files of a category whose name or description matched are not filtered by the search text
          searchQuery: category.category_matched ? null : searchQuery,
          isLoading: false,
          hasMore: category.assets_count > category.preview_assets.length,
        }
        categoryStates.set(category.id, state)

        category.preview_assets.forEach((asset) => {
          assetsGrid.appendChild(buildAssetCard(asset))
        })

        assetsGrid.addEventListener('scroll', () => {
          updateChevronVisibility(assetsGrid, leftChevron, rightChevron)

          const activeState = categoryStates.get(category.id)
          if (!activeState || activeState.isLoading || !activeState.hasMore) {
            return
          }

          const threshold = 120
          if (getHorizontalScrollPosition(assetsGrid).end <= threshold) {
            loadMoreAssets(category.id, assetsGrid)
          }
        })

        assetsGrid.addEventListener(
          'wheel',
          (event) => {
            if (Math.abs(event.deltaY) <= Math.abs(event.deltaX)) {
              return
            }
            // Let the page scroll when the row cannot move further in this direction.
            const { start, end } = getHorizontalScrollPosition(assetsGrid)
            if ((event.deltaY > 0 ? end : start) <= 1) return
            scrollTowardsEnd(assetsGrid, event.deltaY)
            event.preventDefault()
          },
          { passive: false },
        )

        leftChevron.addEventListener('click', () => {
          const card = assetsGrid.querySelector('.media-asset-col')
          const cardWidth = card ? card.getBoundingClientRect().width : 160
          assetsGrid.scrollLeft -= cardWidth * 2
        })

        rightChevron.addEventListener('click', () => {
          const card = assetsGrid.querySelector('.media-asset-col')
          const cardWidth = card ? card.getBoundingClientRect().width : 160
          assetsGrid.scrollLeft += cardWidth * 2
        })

        assetsWrapper.appendChild(assetsGrid)
        assetsWrapper.appendChild(chevrons)
        categorySection.appendChild(assetsWrapper)

        updateChevronVisibility(assetsGrid, leftChevron, rightChevron)
        ensureScrollable(category.id, assetsGrid)
      }

      // View all link
      const viewAllLink = document.createElement('a')
      const viewAllParams = new URLSearchParams()
      if (searchQuery && !category.category_matched) {
        viewAllParams.set('search', searchQuery)
      }
      if (fileType) {
        viewAllParams.set('file_type', fileType)
      }
      const viewAllQuery = viewAllParams.toString()
      viewAllLink.href =
        categoryWebUrl.replace('CATEGORY-ID', category.id) +
        (viewAllQuery ? `?${viewAllQuery}` : '')
      viewAllLink.classList.add('btn', 'btn-primary', 'btn-sm')
      if (translations.view_all_category) {
        viewAllLink.textContent = translations.view_all_category.replace(
          '%category%',
          category.name,
        )
      } else {
        viewAllLink.textContent = `${translations.view_all} ${category.name}`
      }
      categorySection.appendChild(viewAllLink)
    })
  }

  function loadMoreCategoriesIfNearEnd() {
    if (
      isLoadingCategories ||
      !categoriesHasMore ||
      !categoriesNextCursor ||
      categoriesLoadFailed
    ) {
      return
    }

    const threshold = 240
    const scrollPosition = window.innerHeight + window.scrollY
    const pageHeight = document.documentElement.scrollHeight
    if (scrollPosition >= pageHeight - threshold) {
      loadCategories(categoriesNextCursor, true)
    }
  }

  function setupRetry() {
    document.getElementById('load-error-retry').addEventListener('click', () => {
      loadCategories(categoriesNextCursor, true)
    })
  }

  function setupDownloadActions() {
    const downloadBtn = document.getElementById('top-app-bar__btn-download-selection')
    const cancelBtn = document.getElementById('top-app-bar__btn-cancel-download-selection')

    if (downloadBtn) {
      downloadBtn.onclick = () => {
        downloadList.forEach((file) => {
          downloadSelectedFile(file)
        })
        if (cancelBtn) {
          cancelBtn.click()
        }
      }
    }

    if (cancelBtn) {
      cancelBtn.onclick = () => {
        downloadList.forEach((file) => {
          const card = document.getElementById(`media-asset-card-${file.id}`)
          if (card) {
            setCardSelected(card, false)
          }
        })
        downloadList.length = 0
        updateDownloadCount()
        if (typeof showTopBarDefault === 'function') {
          showTopBarDefault()
        }
      }
    }
  }

  function updateDownloadCount() {
    const downloadCountEl = document.getElementById('top-app-bar__download-nr-selected')
    if (!downloadCountEl) {
      return
    }

    let elementsText = `${downloadList.length} `
    if (downloadList.length === 1) {
      elementsText += translations.elementsSingular
    } else {
      elementsText += translations.elementsPlural
    }
    downloadCountEl.innerText = elementsText
  }

  // The class drives the styling, aria-pressed tells assistive technology about the state.
  function setCardSelected(assetCard, selected) {
    assetCard.classList.toggle('selected', selected)
    assetCard.querySelector('.asset-select')?.setAttribute('aria-pressed', String(selected))
  }

  function toggleSelection(assetCard, asset) {
    const index = downloadList.findIndex((item) => item.id === asset.id)
    setCardSelected(assetCard, index === -1)
    if (index === -1) {
      downloadList.push(asset)
    } else {
      downloadList.splice(index, 1)
    }

    updateDownloadCount()
    if (downloadList.length > 0) {
      if (typeof showTopBarDownload === 'function') {
        showTopBarDownload()
      }
    } else if (typeof showTopBarDefault === 'function') {
      showTopBarDefault()
    }
  }

  function buildAssetCard(asset) {
    const assetCol = document.createElement('div')
    assetCol.classList.add('media-asset-col')

    const assetCard = document.createElement('div')
    assetCard.classList.add('card', 'h-100', 'asset-card')
    assetCard.id = `media-asset-card-${asset.id}`
    assetCard.addEventListener('click', () => toggleSelection(assetCard, asset))

    // The button makes the selection reachable by keyboard; its click bubbles to the card.
    const selectBtn = document.createElement('button')
    selectBtn.type = 'button'
    selectBtn.classList.add('asset-select')
    selectBtn.setAttribute('aria-pressed', 'false')
    selectBtn.setAttribute('aria-label', asset.name)
    assetCard.appendChild(selectBtn)

    const checkCircle = document.createElement('i')
    checkCircle.classList.add('material-icons', 'asset-check')
    checkCircle.textContent = 'check_circle'
    assetCard.appendChild(checkCircle)

    // Asset image/preview
    const imageContainer = document.createElement('div')
    imageContainer.classList.add('asset-preview')

    const fileType = (asset.file_type || '').toLowerCase()
    if (fileType === 'image') {
      const picture = createPictureElement(
        asset.thumbnail || null,
        'thumb',
        asset.download_url || null,
        { alt: asset.name, class: 'card-img-top', loading: 'lazy' },
      )
      imageContainer.appendChild(picture)
    } else if (fileType === 'sound') {
      const soundIcon = document.createElement('i')
      soundIcon.classList.add('material-icons', 'asset-icon')
      soundIcon.textContent = 'volume_up'
      imageContainer.appendChild(soundIcon)
    } else {
      const fileIcon = document.createElement('i')
      fileIcon.classList.add('material-icons', 'asset-icon')
      fileIcon.textContent = 'insert_drive_file'
      imageContainer.appendChild(fileIcon)
    }

    assetCard.appendChild(imageContainer)

    // Asset name
    const cardBody = document.createElement('div')
    cardBody.classList.add('card-body', 'p-2')

    const assetName = document.createElement('p')
    assetName.classList.add('card-text', 'small', 'mb-0', 'text-truncate')
    assetName.title = asset.name
    assetName.textContent = asset.name

    cardBody.appendChild(assetName)
    assetCard.appendChild(cardBody)

    assetCol.appendChild(assetCard)
    return assetCol
  }

  function loadMoreAssets(categoryId, assetsGrid) {
    const state = categoryStates.get(categoryId)
    if (!state || state.isLoading || !state.hasMore) {
      return
    }

    state.isLoading = true

    const url = new URL(mediaAssetsApi, window.location.origin)
    url.searchParams.set('category_id', categoryId)
    url.searchParams.set('limit', assetsPerCategory)
    if (state.nextCursor) {
      url.searchParams.set('cursor', state.nextCursor)
    }
    if (state.searchQuery) {
      url.searchParams.set('search', state.searchQuery)
    }
    if (fileType) {
      url.searchParams.set('file_type', fileType)
    }

    fetch(url.toString())
      .then(readJson)
      .then((data) => {
        const assets = data.data || []
        assets.forEach((asset) => {
          assetsGrid.appendChild(buildAssetCard(asset))
        })
        state.nextCursor = data.next_cursor || null
        state.hasMore = data.has_more ?? false

        const wrapper = assetsGrid.closest('.media-assets-wrapper')
        const leftChevron = wrapper?.querySelector('.media-assets-chevron--left')
        const rightChevron = wrapper?.querySelector('.media-assets-chevron--right')
        if (leftChevron && rightChevron) {
          updateChevronVisibility(assetsGrid, leftChevron, rightChevron)
        }
        ensureScrollable(categoryId, assetsGrid)
      })
      .catch((error) => {
        console.error('Error loading more assets', error)
      })
      .finally(() => {
        state.isLoading = false
      })
  }

  function updateChevronVisibility(assetsGrid, leftChevron, rightChevron) {
    const { max, left, right } = getHorizontalScrollPosition(assetsGrid)

    if (max <= 1) {
      leftChevron.style.display = 'none'
      rightChevron.style.display = 'none'
      return
    }

    if (left <= 0) {
      leftChevron.style.display = 'none'
    } else {
      leftChevron.style.display = 'inline-flex'
    }

    if (right <= 1) {
      rightChevron.style.display = 'none'
    } else {
      rightChevron.style.display = 'inline-flex'
    }
  }

  function ensureScrollable(categoryId, assetsGrid) {
    const state = categoryStates.get(categoryId)
    if (!state || state.isLoading || !state.hasMore) {
      return
    }

    if (assetsGrid.scrollWidth <= assetsGrid.clientWidth + 1) {
      loadMoreAssets(categoryId, assetsGrid)
    }
  }

  function downloadSelectedFile(file) {
    if (!file.download_url) {
      console.error('Download URL missing for asset', file)
      return
    }

    const link = document.createElement('a')
    link.href = file.download_url
    link.download = file.name || 'download'
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)

    const fab = document.getElementById('media-library-done-fab')
    if (fab) {
      fab.style.display = ''
    }
  }

  // Initial load
  loadCategories(null)
}
