import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'
import { runInNewContext } from 'node:vm'
import { extractFieldErrors } from '../../assets/Api/ResponseHelper.js'

const source = readFileSync(
  new URL('../../assets/Studio/StudioDetailPage.js', import.meta.url),
  'utf8',
).replace(/^import .*$/gm, '')

// Saves the studio settings against the given answer and returns the snackbar messages.
async function saveSettings(response) {
  let save
  const messages = []
  const elements = {
    'studio-settings__submit-button': {
      addEventListener: (_type, listener) => {
        save = listener
      },
    },
    'studio-admin-settings-modal': {
      dataset: { studioId: '1', transSaveError: 'Failed to save settings.' },
    },
    'js-api-routing': { dataset: { baseUrl: '' } },
  }
  runInNewContext(source, {
    document: {
      getElementById: (id) => elements[id] ?? null,
      querySelector: () => null,
      addEventListener() {},
    },
    app: { register() {} },
    ActivityListController: null,
    CommentController: null,
    JoinRequestsController: null,
    MemberListController: null,
    ProjectListController: null,
    AcceptLanguage: class {
      get() {}
    },
    FormData,
    console: { error() {} },
    extractFieldErrors,
    fetch: async () => response,
    withDisabledButton: (_button, action) => action(),
    showSnackbar: (_id, message) => messages.push(message),
    SnackbarDuration: {},
  })

  save()
  await setImmediate()
  await setImmediate()
  return messages
}

function validationError(details) {
  const error = { code: 422, type: 'validation_error', message: 'Validation failed', details }
  return Response.json({ error }, { status: 422 })
}

for (const [field, message] of [
  ['name', 'Name already in use'],
  ['description', 'Description empty'],
]) {
  test(`refused studio settings show why the ${field} was refused`, async () => {
    assert.deepEqual(await saveSettings(validationError([{ field, message }])), [message])
  })
}

test('an unreadable refusal of studio settings shows the save error', async () => {
  const response = new Response('<html>Bad gateway</html>', { status: 422 })

  assert.deepEqual(await saveSettings(response), ['Failed to save settings.'])
})
