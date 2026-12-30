import { normalizeApiResponse } from '../Api/ResponseHelper'
import { createPictureElement } from '../Layout/ImageVariants'
import { replaceSnackbar, SnackbarDuration } from '../Layout/Snackbar'
import { showTopBarDefault, showTopBarDownload } from '../Layout/TopBar'
import { getFileTypeFilter } from './FileTypeFilter'

export function toggleAudioPreview(audio, setPlaying, onError) {
  if (audio.paused) {
    setPlaying(true)
    const playPromise = audio.play()
    if (playPromise && typeof playPromise.catch === 'function') {
      playPromise.catch((error) => {
        if (error?.name === 'AbortError') return
        setPlaying(false)
        audio.load?.()
        onError?.(error)
      })
    }
  } else {
    setPlaying(false)
    audio.pause()
  }
}

export function MediaLib(
  categoryId,
  categoryName,
  mediaSearchPath,
  flavor,
  translations,
  mediaAssetsApi,
  searchQuery,
) {
  getCategoryFiles(categoryId, mediaSearchPath, flavor)

  function getCategoryFiles(_categoryId, mediaSearchPath, flavor) {
    let downloadList = []
    let hasFailed = false
    let displayedAssets = 0

    const downloadBtn = document.getElementById('top-app-bar__btn-download-selection')
    const cancelBtn = document.getElementById('top-app-bar__btn-cancel-download-selection')
    const skeletonMediaItems = document.getElementById('skeleton-media-items')
    const categoryEl = document.querySelector('#content .category')

    if (downloadBtn) {
      downloadBtn.onclick = () => {
        for (let i = 0; i < downloadList.length; i++) {
          medialibDownloadSelectedFile(downloadList[i])
        }
        if (cancelBtn) {
          cancelBtn.click()
        }
      }
    }

    // The class drives the styling, aria-pressed tells assistive technology about the state.
    function setSelected(mediafileEl, selected) {
      mediafileEl.classList.toggle('selected', selected)
      mediafileEl
        .querySelector('.mediafile__select')
        ?.setAttribute('aria-pressed', String(selected))
    }

    if (cancelBtn) {
      cancelBtn.onclick = () => {
        for (let i = 0; i < downloadList.length; i++) {
          setSelected(document.getElementById(`mediafile-${downloadList[i].id}`), false)
        }
        downloadList = []
        if (typeof showTopBarDefault === 'function') {
          showTopBarDefault()
        }
      }
    }

    // accepted flavors
    const acceptedFlavors = ['pocketcode']
    if (acceptedFlavors.indexOf(flavor) === -1) {
      acceptedFlavors.push(flavor)
    }

    // api url - new media library API
    const limit = 20
    let nextCursor = null
    let isLoading = false
    let hasMore = true

    const loadErrorEl = document.getElementById('load-error')

    function removeSkeletonMediaItems() {
      if (skeletonMediaItems) {
        skeletonMediaItems.remove()
      }
    }

    function showCategoryContent() {
      removeSkeletonMediaItems()

      if (categoryEl) {
        categoryEl.style.display = 'block'
      }
    }

    function buildUrl(cursor) {
      let url
      if (mediaSearchPath !== '' && mediaSearchPath) {
        url = `${mediaSearchPath}&limit=${limit}`
      } else {
        url = `${mediaAssetsApi}&limit=${limit}`
      }
      if (cursor) {
        url += `&cursor=${encodeURIComponent(cursor)}`
      }
      const fileType = getFileTypeFilter()
      if (fileType) {
        url += `&file_type=${fileType}`
      }
      return url
    }

    function loadMoreAssets() {
      if (isLoading || !hasMore) {
        return
      }

      isLoading = true
      hasFailed = false
      if (loadErrorEl) {
        loadErrorEl.style.display = 'none'
      }
      let loadedSuccessfully = false
      fetch(buildUrl(nextCursor))
        .then((response) => {
          // An error answer (e.g. 500) can carry a JSON body too: it is no empty page
          if (!response.ok) {
            throw new Error(`Unexpected response status ${response.status}`)
          }
          return response.json()
        })
        .then((responseData) => {
          // API returns {data: [], next_cursor, has_more}
          const envelope = normalizeApiResponse(responseData)
          const assets = envelope.data || envelope.assets || []
          if (envelope.has_more !== undefined) {
            hasMore = envelope.has_more
          }

          assets.forEach((file) => {
            // Normalize file_type to lowercase (API returns uppercase)
            if (file.file_type) {
              file.file_type = file.file_type.toLowerCase()
            }

            let fileFlavorArray = []
            if ('flavors' in file && Array.isArray(file.flavors)) {
              fileFlavorArray = file.flavors
            } else if (file.flavor) {
              fileFlavorArray.push(file.flavor)
            }

            // A file without any flavor fits every flavor, like in the overview.
            const hasFlavors = fileFlavorArray.length > 0
            const isFlavored = hasFlavors && !fileFlavorArray.includes('pocketcode')
            const flavorFound =
              !hasFlavors || fileFlavorArray.some((item) => acceptedFlavors.includes(item))
            if (!flavorFound) {
              return
            }

            // media container
            const mediafileContainer = document.createElement('div')
            mediafileContainer.classList.add('mediafile')
            mediafileContainer.id = `mediafile-${file.id}`

            // The button makes the selection reachable by keyboard; its click bubbles to the container.
            const selectBtn = document.createElement('button')
            selectBtn.type = 'button'
            selectBtn.classList.add('mediafile__select')
            selectBtn.setAttribute('aria-pressed', 'false')
            selectBtn.setAttribute('aria-label', file.name)
            mediafileContainer.appendChild(selectBtn)

            mediafileContainer.addEventListener('click', () => {
              const indexInDownloadList = downloadList.indexOf(file)
              setSelected(mediafileContainer, indexInDownloadList === -1)

              if (indexInDownloadList === -1) {
                downloadList.push(file)
              } else {
                downloadList.splice(indexInDownloadList, 1)
              }

              let elementsText = `${downloadList.length} `
              // Dispense support for languages where the count would be right.
              // This way there is no need to dynamically load the translation. (No delay - Less requests)
              if (downloadList.length === 1) {
                elementsText += translations.elementsSingular
              } else {
                elementsText += translations.elementsPlural
              }

              const downloadCountEl = document.getElementById('top-app-bar__download-nr-selected')
              if (downloadCountEl) {
                downloadCountEl.innerText = elementsText
              }

              if (downloadList.length > 0) {
                if (typeof showTopBarDownload === 'function') {
                  showTopBarDownload()
                }
              } else {
                if (typeof showTopBarDefault === 'function') {
                  showTopBarDefault()
                }
              }
            })

            if (isFlavored) {
              mediafileContainer.classList.add('flavored')
            }

            // check circle
            const checkCircle = document.createElement('i')
            checkCircle.classList.add('checkbox')
            checkCircle.classList.add('material-icons')
            checkCircle.textContent = 'check_circle'
            mediafileContainer.appendChild(checkCircle)

            // build image
            mediafileContainer.appendChild(buildImageContainer(file))

            // list item
            const listItemElement = document.createElement('div')
            listItemElement.classList.add('text-container')

            let listItemNameElement
            if ('project_url' in file && file.project_url) {
              listItemNameElement = document.createElement('a')
              listItemNameElement.classList.add('name')
              listItemNameElement.classList.add('name--link')
              listItemNameElement.href = file.project_url
              listItemNameElement.textContent = getFileName(file)
            } else {
              listItemNameElement = document.createElement('div')
              listItemNameElement.classList.add('name')
              listItemNameElement.textContent = getFileName(file)
            }

            const listItemDescriptionElement = document.createElement('div')
            listItemDescriptionElement.classList.add('description')
            listItemDescriptionElement.innerHTML = getFileDescription(file)

            listItemElement.appendChild(listItemNameElement)
            listItemElement.appendChild(listItemDescriptionElement)

            mediafileContainer.appendChild(listItemElement)

            // Add to category container (single category per page now)
            const categoryContainer = document.querySelector('#content .category .files')
            if (categoryContainer) {
              categoryContainer.appendChild(mediafileContainer)
              displayedAssets += 1
            }
          })

          nextCursor = envelope.next_cursor || null
          if (envelope.has_more !== undefined) {
            hasMore = envelope.has_more
          } else {
            hasMore = assets.length === limit
          }

          const searchResultsEl = document.getElementById('search-results')
          const searchResultsText = document.getElementById('search-results-text')
          if (searchResultsEl && searchResultsText) {
            if (displayedAssets === 0 && !hasMore) {
              searchResultsText.textContent = translations.noResults
              // The "search results" heading only fits a search
              const heading = searchResultsEl.querySelector('h1')
              if (heading) {
                heading.style.display = searchQuery ? '' : 'none'
              }
              searchResultsEl.style.display = 'block'
            } else {
              searchResultsEl.style.display = 'none'
            }
          }

          showCategoryContent()
          loadedSuccessfully = true
        })
        .catch((error) => {
          console.error(`Error loading media library category ${categoryName}`, error)
          removeSkeletonMediaItems()
          hasFailed = true
          if (loadErrorEl) {
            loadErrorEl.style.display = 'block'
          }
        })
        .finally(() => {
          isLoading = false
          // The files of a page may all be filtered out by flavor. Then the page can't be
          // scrolled, so no scroll event would ever load the next one.
          if (loadedSuccessfully && isNearPageEnd()) {
            loadMoreAssets()
          }
        })
    }

    function isNearPageEnd() {
      const threshold = 240
      const scrollPosition = window.innerHeight + window.scrollY
      const pageHeight = document.documentElement.scrollHeight
      return scrollPosition >= pageHeight - threshold
    }

    window.addEventListener('scroll', () => {
      if (isLoading || !hasMore || hasFailed) {
        return
      }
      if (isNearPageEnd()) {
        loadMoreAssets()
      }
    })

    document.getElementById('load-error-retry')?.addEventListener('click', loadMoreAssets)

    loadMoreAssets()
  }

  function getFileName(file) {
    return file.name // make word breaks easier:
      .replace(/([a-z])([A-Z])/g, '$1​$2') // insert zero-width space between CamelCase
      .replace(/([A-Za-z])([0-9])/g, '$1​$2') // insert zero-width space between letters and numbers
      .replace(/_([A-Za-z0-9])/g, '_​$1') // insert zero-width space between underline and letters
  }

  function getFileDescription(file) {
    let type
    if (file.file_type in translations.type) {
      type = translations.type[file.file_type]
    } else {
      type = translations.type.unknown
    }

    let sizeText = ''
    if (file.size) {
      const size = `${(file.size / (1024 * 1024)).toFixed(2)}MB`
      sizeText = `<br>${translations.size.replace('%size%', size)}`
    }

    return type + sizeText
  }

  function buildImageContainer(file) {
    const imageContainer = document.createElement('div')
    imageContainer.classList.add('img-container')
    let audio, previewBtn

    if (file.file_type === 'image' || file.extension === 'catrobat') {
      imageContainer.setAttribute('data-filetype', 'image')
      imageContainer.appendChild(buildImageFromFile(file))
    } else if (file.file_type === 'sound') {
      imageContainer.setAttribute('data-filetype', 'audio')
      // Every request to the download URL counts as a download, so nothing is loaded before the sound is played.
      audio = new Audio()
      audio.preload = 'none'
      audio.src = file.download_url

      previewBtn = document.createElement('button')
      previewBtn.type = 'button'
      previewBtn.classList.add('audio-control', 'material-icons')
      // The name stays the same while playing, aria-pressed tells assistive technology about the state.
      previewBtn.setAttribute(
        'aria-label',
        translations.playSound.replace('%name%', () => file.name),
      )

      const setPlaying = (playing) => {
        previewBtn.textContent = playing ? 'pause' : 'play_arrow'
        previewBtn.setAttribute('aria-pressed', String(playing))
      }
      setPlaying(false)

      previewBtn.addEventListener('click', (event) => {
        // The file around the button is selected by a click.
        event.stopPropagation()
        toggleAudioPreview(audio, setPlaying, () => {
          replaceSnackbar(
            '#share-snackbar',
            translations.loadError || 'Oops, something did not work. Please try again!',
            SnackbarDuration.error,
          )
        })
      })

      audio.onended = () => setPlaying(false)
      audio.onerror = () => setPlaying(false)

      imageContainer.appendChild(previewBtn)
    } else if (file.file_type === 'video') {
      const videoIcon = document.createElement('i')
      videoIcon.classList.add('media-file-icon', 'material-icons')
      videoIcon.textContent = 'videocam'

      imageContainer.appendChild(videoIcon)
    } else {
      const fileIcon = document.createElement('i')
      fileIcon.classList.add('media-file-icon', 'material-icons')
      fileIcon.textContent = 'insert_drive_file'

      imageContainer.appendChild(fileIcon)
    }

    return imageContainer
  }

  function buildImageFromFile(file) {
    const fallback = file.download_url || null
    const picture = createPictureElement(file.thumbnail || null, 'thumb', fallback, {
      alt: file.name,
      title: file.name,
    })
    if (picture.tagName === 'IMG') {
      picture.addEventListener('error', () => {
        picture.remove()
      })
    } else {
      const img = picture.querySelector('img')
      if (img) {
        img.addEventListener('error', () => {
          picture.remove()
        })
      }
    }
    return picture
  }
}

function medialibDownloadSelectedFile(file) {
  const link = document.createElement('a')
  link.href = file.download_url
  link.download = file.name
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)

  const fab = document.getElementById('media-library-done-fab')
  if (fab) {
    fab.style.display = ''
  }

  return false
}
