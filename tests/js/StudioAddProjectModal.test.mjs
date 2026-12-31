import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const swalCalls = []

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '@hotwired/stimulus') {
      return { url: 'data:text/javascript,export class Controller {}', shortCircuit: true }
    }
    if (specifier === 'sweetalert2') {
      return {
        url: `data:text/javascript,export default { fire: (opts) => { globalThis.__swalCalls.push(opts); return Promise.resolve({ isConfirmed: false }) } }`,
        shortCircuit: true,
      }
    }
    if (specifier === '../../Components/ClipboardHelper') {
      return { url: 'data:text/javascript,export function shareOrCopy() {}', shortCircuit: true }
    }
    if (specifier === '../../Layout/ImageVariants') {
      return {
        url: 'data:text/javascript,export function buildPictureHTML() { return "" }',
        shortCircuit: true,
      }
    }
    if (specifier === '../../Layout/Snackbar') {
      return {
        url: 'data:text/javascript,export const SnackbarDuration = {}; export function showSnackbar() {}',
        shortCircuit: true,
      }
    }
    if (specifier === '../../Studio/AccountStateRefusal.js') {
      return {
        url: 'data:text/javascript,export function handleStudio403() {}',
        shortCircuit: true,
      }
    }
    if (specifier.startsWith('.') && !specifier.endsWith('.js')) {
      return next(`${specifier}.js`, context)
    }
    return next(specifier, context)
  },
})

globalThis.__swalCalls = swalCalls

const { default: StudioProjectListController } = await import(
  '../../assets/controllers/studio/project-list_controller.js'
)

test('openAddProjectModal ignores double clicks while loading and allows reopening after close', async (t) => {
  const prevFetch = globalThis.fetch
  let fetchCalls = 0
  let pendingFetch = Promise.withResolvers()

  globalThis.fetch = () => {
    fetchCalls += 1
    return pendingFetch.promise
  }

  t.after(() => {
    hooks.deregister()
    globalThis.fetch = prevFetch
    swalCalls.length = 0
  })

  const controller = new StudioProjectListController()
  controller.projectsUrlValue = '/api/studios/1/projects'
  controller.element = { dataset: {} }

  const first = controller.openAddProjectModal()
  const second = controller.openAddProjectModal()

  await new Promise((resolve) => setImmediate(resolve))
  assert.equal(fetchCalls, 1)

  pendingFetch.resolve({
    ok: true,
    json: async () => ({ projects: [] }),
  })
  await Promise.all([first, second])

  assert.equal(swalCalls.length, 1)

  pendingFetch = Promise.withResolvers()
  const third = controller.openAddProjectModal()
  await new Promise((resolve) => setImmediate(resolve))
  assert.equal(fetchCalls, 2)
  pendingFetch.resolve({
    ok: true,
    json: async () => ({ projects: [] }),
  })
  await third
  assert.equal(swalCalls.length, 2)
})
