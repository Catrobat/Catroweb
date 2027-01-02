import { escapeHtml } from '../Components/HtmlEscape'
import { compareCode } from './CodeViewDiff'

const KIND_CLASSES = {
  added: 'cv-change--added',
  changed: 'cv-change--changed',
  removed: 'cv-change--removed',
}

// The page has one code view, so its originals and labels are kept here
const originals = new Map()
let labels = {}

export function changeClass({ change }) {
  return change ? ` cv-change ${KIND_CLASSES[change.kind]}` : ''
}

// What happened to an object, script, brick, look or sound compared with the original
export function changeBadge({ change }) {
  if (!change) return ''
  return `<span class="cv-change-badge ${KIND_CLASSES[change.kind]}">${escapeHtml(labels[change.kind])}</span>`
}

// How a changed brick read in the original
export function changeBefore({ change }) {
  if (!change?.before) return ''
  const before = escapeHtml(labels.before.replace('%text%', () => change.before))
  return `<span class="cv-change-before">${before}</span>`
}

// "Compared with the current version of %project%" with a link to the original, and how many objects differ
function describe(status, comparison, { projectName, projectUrl }, dataset) {
  const link = document.createElement('a')
  link.href = projectUrl
  link.dir = 'auto'
  link.textContent = projectName
  const [before, after] = dataset.comparedWith.split('%project%')
  const { added, changed, removed } = comparison
  const summary =
    added + changed + removed === 0
      ? dataset.none
      : dataset.summary
          .replace('%added%', added)
          .replace('%changed%', changed)
          .replace('%removed%', removed)
  const counts = document.createElement('strong')
  counts.textContent = summary
  status.replaceChildren(before, link, after ?? '', document.createElement('br'), counts)
}

/**
 * Adds a button per original of a remix that marks in its code what differs from that original. show(view) renders the
 * code again, which also replaces these controls.
 */
export function bindCodeViewComparison(container, panel, code, comparison, show) {
  const template = container.querySelector('[data-code-comparison-template]')
  if (!template) return

  const controls = template.content.firstElementChild.cloneNode(true)
  const status = controls.querySelector('[data-code-comparison-status]')
  const { dataset } = controls
  labels = {
    added: dataset.added,
    changed: dataset.changed,
    removed: dataset.removed,
    before: dataset.before,
  }
  panel.prepend(controls)

  const pressed = comparison && findButton(controls, comparison.url)
  if (pressed) {
    pressed.setAttribute('aria-pressed', 'true')
    describe(status, comparison, pressed.dataset, dataset)
  }

  function showAndKeepFocus(view, button) {
    const focused = document.activeElement === button
    show(view)
    if (focused) findButton(panel, button.dataset.codeUrl)?.focus()
  }

  let loading = false
  controls.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-code-compare]')
    if (!button || loading) return
    if (button === pressed) {
      showAndKeepFocus(code, button)
      return
    }

    const url = button.dataset.codeUrl
    loading = true
    status.textContent = dataset.loading
    try {
      if (!originals.has(url)) {
        const response = await fetch(url, { credentials: 'same-origin' })
        if (!response.ok) throw new Error(`HTTP ${response.status}`)
        originals.set(url, await response.json())
      }
      // The code view was loaded again in the meantime
      if (!button.isConnected) return
      const view = compareCode(code, originals.get(url))
      showAndKeepFocus({ ...view, comparison: { ...view.comparison, url } }, button)
    } catch (error) {
      console.error('Failed to compare the code', error)
      status.textContent = dataset.error
    } finally {
      loading = false
    }
  })
}

function findButton(parent, url) {
  return Array.from(parent.querySelectorAll('[data-code-compare]')).find(
    (button) => button.dataset.codeUrl === url,
  )
}
