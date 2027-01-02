import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const stubs = [
  'export class Controller {}',
  'export const escapeHtml = (s) => String(s); export const escapeAttr = (s) => String(s)',
  'export const getPageLocales = () => "en"; export const shareOrCopy = (url) => { globalThis.shared = url }',
  'export const SnackbarDuration = {}; export const showSnackbar = () => {}',
  'export const buildPictureHTML = () => ""; export const createPictureElement = () => ({})',
  'export const withDisabledButton = () => {}; export const handleStudio403 = () => {}',
  'export const normalizeApiResponse = (data) => data',
  'export const getHorizontalScrollPosition = () => ({})',
  'export const showCustomTopBarTitle = () => {}; export const showDefaultTopBarTitle = () => {}',
].join('\n')

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (/(StudioPageUrl|ProjectList|_controller)(\.js)?$/.test(specifier)) {
      return next(specifier, context)
    }
    return {
      url: `data:text/javascript,${encodeURIComponent(stubs)}`,
      format: 'module',
      shortCircuit: true,
    }
  },
})
const { ProjectList } = await import('../../assets/Project/ProjectList.js')
const { default: ActivityListController } = await import(
  '../../assets/controllers/studio/activity-list_controller.js'
)
const { default: ProjectListController } = await import(
  '../../assets/controllers/studio/project-list_controller.js'
)
hooks.deregister()

const header = { dataset: { baseUrl: '/index.php', theme: 'luna' } }

function makeElement() {
  return { dataset: {}, children: [], appendChild: (child) => child }
}

function fakeDom(t, list) {
  globalThis.window = { location: { origin: 'https://share.catrobat.org' } }
  globalThis.document = {
    getElementById: (id) => (id === 'studio-header' ? header : list),
    createElement: makeElement,
  }
  t.after(() => {
    delete globalThis.window
    delete globalThis.document
  })
}

test('studio activity links to the profile in the current flavor', async (t) => {
  const entries = []
  fakeDom(t, { appendChild: (entry) => entries.push(entry) })
  t.mock.method(globalThis, 'fetch', async () => ({
    ok: true,
    json: async () => ({ data: [{ type: 'user', user_id: '7', username: 'Cat' }] }),
  }))
  const controller = new ActivityListController()
  controller.activitiesUrlValue = '/api/studios/1/activities'
  controller.element = { dataset: {} }
  controller.loadMoreTarget = {}

  await controller.loadActivities()

  assert.match(entries[0].innerHTML, /href="\/index\.php\/luna\/user\/7"/)
})

test('sharing a studio project copies the link of the current flavor', (t) => {
  fakeDom(t)
  const controller = new ProjectListController()
  controller.element = { dataset: {} }

  controller._shareProject('abc')

  assert.equal(globalThis.shared, 'https://share.catrobat.org/index.php/luna/project/abc')
})

test('studio and user cards link into the flavor of their list', (t) => {
  fakeDom(t)
  const list = Object.create(ProjectList.prototype)
  list.theme = 'luna'
  list.container = { dataset: { baseUrl: '/index.php' } }

  assert.equal(list.generateStudioElement({ id: '3' }).href, '/index.php/luna/studio/3')
  assert.equal(list.generateUserElement({ id: '7' }).href, '/index.php/luna/user/7')
})
