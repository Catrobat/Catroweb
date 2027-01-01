import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '@hotwired/stimulus') {
      return { url: 'data:text/javascript,export class Controller {}', shortCircuit: true }
    }
    if (specifier === '../../Components/RetentionTooltip') {
      return { url: 'data:text/javascript,export {}', shortCircuit: true }
    }
    if (specifier === '../../Layout/Snackbar') {
      return {
        url: 'data:text/javascript,export const SnackbarDuration = {}; export function replaceSnackbar() {}',
        shortCircuit: true,
      }
    }
    if (specifier.startsWith('.') && !specifier.endsWith('.js')) {
      return next(`${specifier}.js`, context)
    }
    return next(specifier, context)
  },
})

const { default: BrowseController } = await import(
  '../../assets/controllers/project/browse_controller.js'
)
hooks.deregister()

function makeContainer() {
  return {
    innerHTML: '',
    style: {},
    dataset: {},
    insertAdjacentHTML(_pos, html) {
      this.innerHTML += html
    },
    querySelectorAll() {
      return []
    },
    querySelector() {
      return null
    },
  }
}

test('selectExploreSort updates category, syncs menu UI, resets cursor, and discards stale responses', async (t) => {
  const firstFetch = Promise.withResolvers()
  const secondFetch = Promise.withResolvers()
  const requestedUrls = []
  let replacedUrl = null

  const prevWindow = globalThis.window
  const prevDocument = globalThis.document
  const prevFetch = globalThis.fetch

  globalThis.window = {
    location: { href: 'https://share.catrobat.org/app/projects', search: '' },
    history: {
      replaceState(_state, _title, url) {
        replacedUrl = url
      },
    },
  }
  globalThis.document = { documentElement: { lang: 'en' }, addEventListener() {} }
  globalThis.fetch = (url) => {
    requestedUrls.push(String(url))
    return requestedUrls.length === 1 ? firstFetch.promise : secondFetch.promise
  }

  t.after(() => {
    globalThis.window = prevWindow
    globalThis.document = prevDocument
    globalThis.fetch = prevFetch
  })

  const makeOption = (sort, label) => {
    const attrs = {}
    return {
      dataset: { sort },
      setAttribute: (k, v) => {
        attrs[k] = v
      },
      getAttribute: (k) => attrs[k],
      querySelector: () => ({ textContent: label }),
    }
  }
  const options = [
    makeOption('random', 'Random projects'),
    makeOption('most_downloaded', 'Most downloaded'),
  ]
  const buttonAttrs = {}
  const controller = new BrowseController()
  controller.apiBaseUrlValue = '/api'
  controller.projectDetailPathValue = '/app/project/__ID__'
  controller.tagValue = ''
  controller.extensionValue = ''
  controller.element = { dataset: {}, querySelectorAll: () => [] }
  controller.translations = { explore: 'Explore', noExplore: 'None', loadError: 'Error' }
  controller.exploreProjectsTarget = makeContainer()
  controller.hasExploreProjectsTarget = true
  controller.exploreProjectsRetryTarget = { hidden: false }
  controller.hasExploreProjectsRetryTarget = true
  controller.loadMoreTarget = { style: {} }
  controller.hasLoadMoreTarget = true
  let buttonFocused = false
  controller.sortButtonTarget = {
    setAttribute: (k, v) => (buttonAttrs[k] = v),
    focus: () => {
      buttonFocused = true
    },
  }
  controller.hasSortButtonTarget = true
  controller.sortLabelTarget = { textContent: 'Random projects' }
  controller.hasSortLabelTarget = true
  controller.sortMenuTarget = {
    hidden: false,
    contains: () => true,
    querySelectorAll: () => options,
  }
  controller.hasSortMenuTarget = true
  controller.exploreCursor = 'cursor-1'
  controller.hasMoreExplore = true
  controller.exploreLoading = false
  controller.exploreGeneration = 0
  controller.exploreCategory = 'random'
  controller._projectsMap = {}

  const initialLoad = controller._fetchExploreProjects()
  controller.selectExploreSort({ currentTarget: { dataset: { sort: 'most_downloaded' } } })

  assert.equal(controller.exploreCategory, 'most_downloaded')
  assert.equal(controller.sortMenuTarget.hidden, true)
  assert.equal(buttonFocused, true)
  assert.equal(controller.exploreProjectsRetryTarget.hidden, true)
  assert.equal(buttonAttrs['aria-expanded'], 'false')
  assert.equal(controller.sortLabelTarget.textContent, 'Most downloaded')
  assert.equal(options[0].getAttribute('aria-checked'), 'false')
  assert.equal(options[1].getAttribute('aria-checked'), 'true')
  assert.equal(replacedUrl, 'https://share.catrobat.org/app/projects?sort=most_downloaded')
  assert.match(requestedUrls[0], /category=random/)
  assert.match(requestedUrls[1], /category=most_downloaded/)
  assert.doesNotMatch(requestedUrls[1], /cursor=/)

  secondFetch.resolve({
    ok: true,
    json: async () => ({
      data: [{ id: 'top-1', name: 'Top Downloaded', downloads: 99, views: 200 }],
      has_more: false,
      next_cursor: null,
    }),
  })
  firstFetch.resolve({
    ok: true,
    json: async () => ({
      data: [{ id: 'stale-1', name: 'Stale Random', downloads: 1, views: 2 }],
      has_more: true,
      next_cursor: 'cursor-2',
    }),
  })

  await initialLoad
  await new Promise((resolve) => setTimeout(resolve, 10))

  assert.match(controller.exploreProjectsTarget.innerHTML, /Top Downloaded/)
  assert.doesNotMatch(controller.exploreProjectsTarget.innerHTML, /Stale Random/)
  assert.equal(controller.hasMoreExplore, false)
  assert.equal(controller.exploreProjectsRetryTarget.hidden, true)
})

test('selectExploreSort aborts superseded retry request, releases retry button, and syncs filter chip links', async (t) => {
  const prevWindow = globalThis.window
  const prevDocument = globalThis.document
  const prevFetch = globalThis.fetch

  const chipAttrs = { href: '/app/projects?extension=Arduino' }
  const chip = {
    getAttribute: (name) => chipAttrs[name] ?? null,
    setAttribute: (name, value) => {
      chipAttrs[name] = value
    },
  }

  let fetchCount = 0
  let abortedFirst = false
  const secondFetch = Promise.withResolvers()

  globalThis.window = {
    location: {
      href: 'https://share.catrobat.org/app/projects?tag=Game',
      origin: 'https://share.catrobat.org',
      search: '?tag=Game',
    },
    history: { replaceState() {} },
  }
  globalThis.document = { documentElement: { lang: 'en' }, addEventListener() {} }
  globalThis.fetch = (_url, options) => {
    fetchCount += 1
    if (fetchCount === 1) {
      return new Promise((_resolve, reject) => {
        options?.signal?.addEventListener('abort', () => {
          abortedFirst = true
          const err = new Error('Aborted')
          err.name = 'AbortError'
          reject(err)
        })
      })
    }
    return secondFetch.promise
  }

  t.after(() => {
    globalThis.window = prevWindow
    globalThis.document = prevDocument
    globalThis.fetch = prevFetch
  })

  const controller = new BrowseController()
  controller.apiBaseUrlValue = '/api'
  controller.projectDetailPathValue = '/app/project/__ID__'
  controller.tagValue = 'Game'
  controller.extensionValue = ''
  controller.element = {
    dataset: {},
    querySelectorAll: (selector) => (selector === '.projects-filter-chip' ? [chip] : []),
  }
  controller.translations = { explore: 'Explore', noExplore: 'None', loadError: 'Error' }
  controller.exploreProjectsTarget = makeContainer()
  controller.hasExploreProjectsTarget = true
  controller.exploreProjectsRetryTarget = { hidden: false }
  controller.hasExploreProjectsRetryTarget = true
  controller.loadMoreTarget = { style: {} }
  controller.hasLoadMoreTarget = true
  controller.sortMenuTarget = { hidden: true, querySelectorAll: () => [] }
  controller.hasSortMenuTarget = true
  controller.exploreCursor = null
  controller.hasMoreExplore = true
  controller.exploreLoading = false
  controller.exploreGeneration = 0
  controller.exploreCategory = 'recent'
  controller._projectsMap = {}

  controller._syncSortUI()
  assert.equal(chipAttrs.href, '/app/projects?extension=Arduino&sort=recent')

  const retryButton = { disabled: false }
  const retryPromise = controller.retryExploreProjects({ currentTarget: retryButton })
  assert.equal(retryButton.disabled, true)

  controller.selectExploreSort({ currentTarget: { dataset: { sort: 'most_viewed' } } })
  await retryPromise

  assert.equal(abortedFirst, true)
  assert.equal(retryButton.disabled, false)
  assert.equal(chipAttrs.href, '/app/projects?extension=Arduino&sort=most_viewed')

  secondFetch.resolve({
    ok: true,
    json: async () => ({ data: [], has_more: false, next_cursor: null }),
  })
  await new Promise((resolve) => setTimeout(resolve, 10))
})

test('toggleSortMenu focuses selected item and onSortMenuKeydown navigates items', (t) => {
  const prevDocument = globalThis.document
  const focused = []
  const makeItem = (sort, checked) => {
    const item = {
      dataset: { sort },
      getAttribute: (k) => (k === 'aria-checked' ? String(checked) : null),
      focus: () => {
        globalThis.document.activeElement = item
        focused.push(sort)
      },
    }
    return item
  }
  const items = [
    makeItem('random', false),
    makeItem('recent', true),
    makeItem('most_viewed', false),
  ]

  globalThis.document = { activeElement: null }
  t.after(() => {
    globalThis.document = prevDocument
  })

  const controller = new BrowseController()
  controller.element = { querySelectorAll: () => [] }
  controller.sortButtonTarget = { setAttribute() {} }
  controller.hasSortButtonTarget = true
  controller.sortMenuTarget = {
    hidden: true,
    querySelector: (selector) => (selector.includes('aria-checked="true"') ? items[1] : items[0]),
    querySelectorAll: () => items,
  }
  controller.hasSortMenuTarget = true

  controller.toggleSortMenu({ stopPropagation() {} })
  assert.equal(controller.sortMenuTarget.hidden, false)
  assert.equal(focused.at(-1), 'recent')

  let prevented = false
  controller.onSortMenuKeydown({ key: 'ArrowDown', preventDefault: () => (prevented = true) })
  assert.equal(prevented, true)
  assert.equal(focused.at(-1), 'most_viewed')

  controller.onSortMenuKeydown({ key: 'ArrowDown', preventDefault() {} })
  assert.equal(focused.at(-1), 'random')

  controller.onSortMenuKeydown({ key: 'ArrowUp', preventDefault() {} })
  assert.equal(focused.at(-1), 'most_viewed')

  controller.onSortMenuKeydown({ key: 'Home', preventDefault() {} })
  assert.equal(focused.at(-1), 'random')

  controller.onSortMenuKeydown({ key: 'End', preventDefault() {} })
  assert.equal(focused.at(-1), 'most_viewed')
})

test('outside-click dropdown handling stops when the browse controller disconnects', (t) => {
  const prevDocument = globalThis.document
  const prevWindow = globalThis.window
  globalThis.document = new EventTarget()
  globalThis.window = { location: { search: '' } }
  t.after(() => {
    globalThis.document = prevDocument
    globalThis.window = prevWindow
  })
  const dropdown = { style: { display: 'block' } }
  const attributes = {}
  const menuButton = {
    setAttribute: (name, value) => {
      attributes[name] = value
    },
  }
  const container = makeContainer()
  container.querySelectorAll = (selector) =>
    selector === '.projects-list-item--dropdown' ? [dropdown] : []
  const controller = new BrowseController()
  controller.element = {
    dataset: {},
    querySelectorAll: (selector) => {
      if (selector === '.projects-list-item--dropdown') return [dropdown]
      if (selector === '.projects-list-item--menu-btn') return [menuButton]
      return []
    },
  }
  controller._fetchExploreProjects = () => {}
  controller.connect()
  controller._bindCardEvents(container)
  document.dispatchEvent(new Event('click'))
  assert.equal(dropdown.style.display, 'none')
  assert.equal(attributes['aria-expanded'], 'false')

  controller.disconnect()
  dropdown.style.display = 'block'
  document.dispatchEvent(new Event('click'))
  assert.equal(dropdown.style.display, 'block')

  controller.connect()
  document.dispatchEvent(new Event('click'))
  assert.equal(dropdown.style.display, 'none')
  controller.disconnect()
})
