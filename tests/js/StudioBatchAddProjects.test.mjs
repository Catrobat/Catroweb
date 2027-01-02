import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const module = (source) => ({
  url: `data:text/javascript,${encodeURIComponent(source)}`,
  format: 'module',
  shortCircuit: true,
})

// Resolve extensionless imports as Vite does. Snackbars are recorded.
registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '@hotwired/stimulus') return module('export class Controller {}')
    if (specifier.endsWith('/Snackbar')) {
      return module(
        'export const SnackbarDuration = {}; export function showSnackbar(_id, text) { globalThis.__snackbars.push(text) }',
      )
    }
    const path = /^\.\.?\//.test(specifier) && !/\.m?js$/.test(specifier) ? '.js' : ''
    const resolved = next(specifier + path, context)
    return resolved.url.includes('/assets/') ? { ...resolved, format: 'module' } : resolved
  },
})

const { default: ProjectListController } = await import(
  '../../assets/controllers/studio/project-list_controller.js'
)

const projectIds = Array.from({ length: 120 }, (_, i) => `project-${i}`)

// Answers each request like the API, which takes at most 50 projects at once.
async function addProjects(statusOfRequest = () => 200) {
  const batches = []
  const count = { textContent: '(0)' }
  globalThis.__snackbars = []
  globalThis.document = { getElementById: () => count }
  globalThis.fetch = async (_url, options) => {
    const ids = JSON.parse(options.body).project_ids
    batches.push(ids)
    const status = ids.length > 50 ? 400 : statusOfRequest(batches.length)
    return { ok: status === 200, status, json: async () => ({ added: ids, failed: [] }) }
  }
  const controller = Object.assign(new ProjectListController(), {
    element: { dataset: {} },
    batchAddProjectsUrlValue: '/url',
  })

  await controller.batchAddProjects(projectIds)

  return { batches, count: count.textContent, snackbars: globalThis.__snackbars }
}

test('more projects than one request takes are added in several requests', async () => {
  const { batches, count, snackbars } = await addProjects()

  assert.deepEqual(
    batches.map((ids) => ids.length),
    [50, 50, 20],
  )
  assert.deepEqual(batches.flat(), projectIds)
  assert.equal(count, '(120)')
  assert.deepEqual(snackbars, [])
})

test('a refused request stops the rest and keeps the count of what was added', async () => {
  const { batches, count, snackbars } = await addProjects((request) => (request === 2 ? 429 : 200))

  assert.equal(batches.length, 2)
  assert.equal(count, '(50)')
  assert.deepEqual(snackbars, ['Failed to add projects.'])
})

for (const hasProjects of [true, false]) {
  test(`an empty final page shows the empty message only without existing projects (${hasProjects})`, async () => {
    globalThis.window = { location: { origin: 'https://example.org' } }
    globalThis.fetch = async () => ({
      ok: true,
      json: async () => ({ data: [], has_more: false, next_cursor: null }),
    })
    const controller = Object.assign(new ProjectListController(), {
      projectsUrlValue: '/api/studios/1/projects',
      cursor: hasProjects ? 'last-page' : null,
      containerTarget: {
        querySelector: (selector) => {
          assert.equal(selector, '.projects-list-item-wrapper:not(.js-skeleton)')
          return hasProjects ? {} : null
        },
        querySelectorAll: () => [],
      },
      noProjectsTarget: { style: { display: 'none' } },
      loadMoreTarget: { querySelector: () => null, style: {} },
    })
    await controller.loadProjects()
    assert.equal(controller.noProjectsTarget.style.display, hasProjects ? 'none' : 'block')
    assert.equal(controller.loadMoreTarget.style.display, 'none')
    assert.equal(controller.loading, false)
  })
}
