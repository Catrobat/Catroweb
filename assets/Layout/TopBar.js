import { MDCTopAppBar } from '@material/top-app-bar'
import '@material/web/iconbutton/icon-button.js'
import { showSnackbar } from './Snackbar'

import './TopBar.css'

const topAppBarElement = document.querySelector('.mdc-top-app-bar')
const mdcObject = topAppBarElement ? new MDCTopAppBar(topAppBarElement) : null

const title = document.querySelector('#top-app-bar__title')
const toggleSidebarButton = document.querySelector('#top-app-bar__btn-sidebar-toggle')
let backButton = document.querySelector('#top-app-bar__back__btn-back')

if (backButton?.dataset.backPath) {
  backButton.addEventListener('click', () => {
    window.location.href = backButton.dataset.backPath
  })
}

const searchButton = document.querySelector('#top-app-bar__btn-search')
const searchBackButton = document.querySelector('#top-app-bar__btn-search-back')
const searchClearButton = document.querySelector('#top-app-bar__btn-search-clear')
const searchInput = document.querySelector('#top-app-bar__search-input')
const searchForm = document.querySelector('#top-app-bar__search-form')

const optionsButton = document.querySelector('#top-app-bar__btn-options')
const optionsMenuEl = document.querySelector('#top-app-bar__options-menu')
const optionsMenu = optionsMenuEl

// Pages without a menu (login, registration) don't need it. A click before it has loaded still opens it:
// md-menu picks up `open` when it is defined.
if (optionsMenuEl) import('./TopBarMenu')

// Menu items that open Bootstrap modals (data-bs-toggle) steal focus while
// md-menu is mid-close, leaving it stuck at open=true with its light-dismiss
// listeners swallowing the next click. Force the close on item selection.
optionsMenuEl?.addEventListener('click', (event) => {
  if (event.target.closest('md-menu-item')) {
    // Defer so document-level handlers (Bootstrap's data-bs-toggle) still
    // see the click before the menu closes.
    window.setTimeout(() => {
      optionsMenuEl.open = false
    }, 0)
  }
})

const defaultAppBarHref = title.getAttribute('href')
const defaultTitle = title.innerHTML

const searchUrl = document.querySelector('.js-header').dataset.pathSearchUrl
const sameSearchMessage = document.querySelector('.js-header').dataset.sameSearchMessage

const SEARCH_PARAM = 'search'

function getSearchQuery() {
  return new URLSearchParams(window.location.search).get(SEARCH_PARAM)
}

function hasSearchQuery() {
  const query = getSearchQuery()
  return query !== null && query.trim() !== ''
}

function isOnSearchPage() {
  return window.location.pathname.includes('/search/') || hasSearchQuery()
}

searchButton?.addEventListener('click', () => {
  showTopBarSearch()
})
searchBackButton?.addEventListener('click', () => {
  handleSearchBackButton()
})
searchClearButton?.addEventListener('click', () => {
  clearTopBarSearch()
})
searchInput?.addEventListener('input', () => {
  controlTopBarSearchClearButton()
})
searchInput?.addEventListener('change', () => {
  controlTopBarSearchClearButton()
})
searchInput?.addEventListener('keydown', (event) => {
  if (event.key !== 'Escape' || event.isComposing) return
  event.preventDefault()
  if (searchInput.value) {
    clearTopBarSearch()
  } else {
    handleSearchBackButton()
  }
})
searchForm?.addEventListener('submit', (event) => {
  submitSearchForm(event)
})
optionsButton?.addEventListener('click', () => {
  showTopBarOptions()
})

export function showTopBarDownload() {
  hideTopBars()
  document.querySelector('#top-app-bar__media-library-download').style.display = 'flex'
}

export function showTopBarDefault() {
  hideTopBars()
  document.querySelector('#top-app-bar__default').style.display = 'flex'
}

export function showCustomTopBarTitle(titleText, onBack) {
  title.textContent = titleText
  title.removeAttribute('href')
  if (backButton) {
    backButton.style.display = 'none'
  }

  document.querySelector('.mdc-top-app-bar').style.top = '0'
  if (mdcObject) mdcObject.setScrollTarget(document.createElement('div'))
  if (typeof onBack === 'function') {
    backButton = document.createElement('button')
    backButton.id = 'top-app-bar__back__btn-back'
    backButton.className = 'material-icons mdc-top-app-bar__action-item mdc-icon-button'
    backButton.setAttribute('aria-label', 'Back to previous page')
    backButton.textContent = 'arrow_back'
    toggleSidebarButton.parentNode.insertBefore(backButton, toggleSidebarButton.nextSibling)
    toggleSidebarButton.style.display = 'none'
    backButton.style.display = 'block'
    backButton.addEventListener('click', onBack)
  }
}

export function showDefaultTopBarTitle() {
  title.innerHTML = defaultTitle
  title.setAttribute('href', defaultAppBarHref)
  toggleSidebarButton.style.display = 'block'
  if (backButton) backButton.style.display = 'none'
  if (mdcObject) mdcObject.setScrollTarget(window)
}

function submitSearchForm(event) {
  event.preventDefault()
  const query = searchInput.value.trim()
  // Started on a docs page: the search page shows the docs results first.
  const context = document.querySelector('.js-header').dataset.searchContext
  const targetUrl = searchUrl + encodeURIComponent(query) + (context ? `?context=${context}` : '')

  const target = new URL(targetUrl, window.location.origin)
  const current = new URL(window.location.href)
  if (target.pathname !== current.pathname || target.search !== current.search) {
    window.location.href = targetUrl
  } else {
    showSnackbar('#share-snackbar', sameSearchMessage)
  }
}

function hideTopBars() {
  const topBarRows = document.querySelectorAll('.mdc-top-app-bar__row')
  topBarRows.forEach((row) => {
    row.style.display = 'none'
  })
}

const PREVIOUS_NON_SEARCH_URL_KEY = 'previousNonSearchUrl'
let searchBarPushedState = false

export function getStoredNonSearchUrl() {
  try {
    return sessionStorage.getItem(PREVIOUS_NON_SEARCH_URL_KEY)
  } catch {
    return null
  }
}

export function setStoredNonSearchUrl(url) {
  try {
    sessionStorage.setItem(PREVIOUS_NON_SEARCH_URL_KEY, url)
  } catch {
    // Ignore storage access errors in private browsing or restricted contexts.
  }
}

export function clearStoredNonSearchUrl() {
  try {
    sessionStorage.removeItem(PREVIOUS_NON_SEARCH_URL_KEY)
  } catch {
    // Ignore storage access errors in private browsing or restricted contexts.
  }
}

// The address belongs to the search started on that page. Once another page is loaded it is outdated.
if (!isOnSearchPage()) {
  clearStoredNonSearchUrl()
}

function closeSearchBar() {
  searchBarPushedState = false
  clearStoredNonSearchUrl()
  showTopBarDefault()
  searchButton?.focus()
}

function handleSearchBackButton() {
  const previousUrl = getStoredNonSearchUrl()

  if (!isOnSearchPage()) {
    // Only the search bar was shown, no navigation happened
    if (searchBarPushedState) {
      // Pop the state we pushed when opening the search bar
      window.history.back()
    } else {
      closeSearchBar()
    }
    return
  }

  if (previousUrl) {
    clearStoredNonSearchUrl()
    window.location.href = previousUrl
  } else if (window.history.length > 1) {
    window.history.back()
  } else {
    closeSearchBar()
  }
}

window.addEventListener('popstate', (event) => {
  if (searchBarPushedState && event.state?.type !== 'search-bar-open') {
    closeSearchBar()
  }
})

function showTopBarOptions() {
  if (optionsMenu) {
    optionsMenu.open = true
  }
}

export function showTopBarSearch() {
  hideTopBars()
  document.querySelector('#top-app-bar__search').style.display = 'flex'
  searchInput.focus()
  if (!isOnSearchPage()) {
    setStoredNonSearchUrl(window.location.href)
    if (!searchBarPushedState) {
      searchBarPushedState = true
      window.history.pushState({ type: 'search-bar-open' }, '', window.location.href)
    }
  }
}

export function controlTopBarSearchClearButton() {
  if (searchInput.value) {
    searchClearButton.style.display = 'block'
  } else {
    searchClearButton.style.display = 'none'
  }
}

function clearTopBarSearch() {
  searchInput.value = ''
  searchClearButton.style.display = 'none'

  if (hasSearchQuery()) {
    const url = new URL(window.location.href)
    url.searchParams.delete(SEARCH_PARAM)
    window.location.href = url.pathname + (url.search ? `?${url.searchParams.toString()}` : '')
    return
  }

  searchInput.focus()
}

if (searchInput && hasSearchQuery()) {
  showTopBarSearch()
  searchInput.value = getSearchQuery()
  controlTopBarSearchClearButton()
}
