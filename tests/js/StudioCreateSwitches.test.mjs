import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const switchSource = readFileSync(
  new URL('../../assets/Components/Switch.js', import.meta.url),
  'utf8',
).replace(/^import .*$/gm, '')

const createPageSource = readFileSync(
  new URL('../../assets/Studio/CreatePage.js', import.meta.url),
  'utf8',
).replace(/^import .*$/gm, '')

function createStudioCreateHarness(initialValues = { isPublic: '1', enableComments: '1' }) {
  const handlers = {}
  const switchHandlers = {}
  const requests = []
  let domLoadedHandler = null

  const createSwitch = (id, selected) => ({
    id,
    selected,
    addEventListener(event, fn) {
      switchHandlers[`${id}:${event}`] = fn
    },
  })

  const switches = [
    createSwitch('studio-is-public', initialValues.isPublic === '1'),
    createSwitch('studio-enable-comments', initialValues.enableComments === '1'),
  ]

  const formFields = {
    '#studio-name': { value: 'My Studio' },
    '#studio-description': { value: 'Studio description' },
    '[name="is-public"]': { value: initialValues.isPublic },
    '[name="enable-comments"]': { value: initialValues.enableComments },
  }

  const elements = {
    'top-app-bar__btn-save': {
      disabled: false,
      addEventListener(event, fn) {
        handlers[`save:${event}`] = fn
      },
    },
    'studio-create-form': {
      dataset: {},
      reportValidity: () => true,
      querySelector: (selector) => formFields[selector] ?? null,
    },
    'studio-file-compressed': { style: {} },
    'studio-file-input': { value: '', addEventListener() {} },
    'studio-file-name': { textContent: '', classList: { add() {}, remove() {} } },
    'studio-preview-image': { style: {} },
    'studio-delete-button': { style: {}, addEventListener() {} },
    'js-api-routing': { dataset: { baseUrl: '' } },
    'studio-is-public-native': formFields['[name="is-public"]'],
    'studio-enable-comments-native': formFields['[name="enable-comments"]'],
  }

  const windowObj = { location: { href: '' } }

  const context = {
    FormData,
    console,
    window: windowObj,
    AcceptLanguage: class {
      get() {
        return 'en'
      }
    },
    fetch: async (url, options) => {
      requests.push({ url, options })
      return new Response(null, { status: 201, headers: { Location: '/app/studio/1' } })
    },
    document: {
      querySelectorAll: (selector) => (selector === 'md-switch' ? switches : []),
      getElementById: (id) => elements[id] ?? null,
      addEventListener: (event, fn) => {
        if (event === 'DOMContentLoaded') domLoadedHandler = fn
      },
    },
    isAllowedCoverType: () => true,
    exceedsMaxSize: () => false,
    compressImageIfNeeded: async (file) => ({ file, wasCompressed: false }),
    showValidationMessage() {},
    showSnackbar() {},
    SnackbarDuration: { error: 5000 },
    extractFieldErrors: () => ({}),
  }

  runInNewContext(switchSource, context)
  runInNewContext(createPageSource, context)
  domLoadedHandler()

  return {
    toggleSwitch(id, selected) {
      const control = switches.find((item) => item.id === id)
      control.selected = selected
      switchHandlers[`${id}:change`]()
    },
    async submit() {
      await handlers['save:click']({ preventDefault() {} })
      // submitForm runs async; flush microtasks so fetch settles
      await new Promise((resolve) => setImmediate(resolve))
      return requests.at(-1)
    },
  }
}

test('untouched studio creation switches submit true', async () => {
  const harness = createStudioCreateHarness()
  const request = await harness.submit()
  assert.equal(request.options.body.get('is_public'), 'true')
  assert.equal(request.options.body.get('enable_comments'), 'true')
})

test('toggling studio creation switches off submits false', async () => {
  const harness = createStudioCreateHarness()
  harness.toggleSwitch('studio-is-public', false)
  harness.toggleSwitch('studio-enable-comments', false)

  const request = await harness.submit()
  assert.equal(request.options.body.get('is_public'), 'false')
  assert.equal(request.options.body.get('enable_comments'), 'false')
})

test('toggling studio creation switches off and back on still submits true', async () => {
  const harness = createStudioCreateHarness()
  harness.toggleSwitch('studio-is-public', false)
  harness.toggleSwitch('studio-is-public', true)
  harness.toggleSwitch('studio-enable-comments', false)
  harness.toggleSwitch('studio-enable-comments', true)

  const request = await harness.submit()
  assert.equal(request.options.body.get('is_public'), 'true')
  assert.equal(request.options.body.get('enable_comments'), 'true')
})

test('unselected studio switches submit false untouched and true when turned on', async () => {
  const untouched = createStudioCreateHarness({ isPublic: '', enableComments: '0' })
  const firstRequest = await untouched.submit()
  assert.equal(firstRequest.options.body.get('is_public'), 'false')
  assert.equal(firstRequest.options.body.get('enable_comments'), 'false')

  const toggledOn = createStudioCreateHarness({ isPublic: '', enableComments: '0' })
  toggledOn.toggleSwitch('studio-is-public', true)
  toggledOn.toggleSwitch('studio-enable-comments', true)
  const secondRequest = await toggledOn.submit()
  assert.equal(secondRequest.options.body.get('is_public'), 'true')
  assert.equal(secondRequest.options.body.get('enable_comments'), 'true')
})
