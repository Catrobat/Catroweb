import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

// Resolve the editor's extensionless imports as Vite does and isolate the top bar.
const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../Layout/TopBar') {
      return {
        url: 'data:text/javascript,export function showCustomTopBarTitle() {} export function showDefaultTopBarTitle() {}',
        format: 'module',
        shortCircuit: true,
      }
    }
    if (specifier === '../Layout/Snackbar') {
      return {
        url: 'data:text/javascript,export const SnackbarDuration = { error: 5000 }; export function showSnackbar() {}',
        format: 'module',
        shortCircuit: true,
      }
    }
    const path =
      /^\.\.\/(Api|Security)\//.test(specifier) || specifier === '../Components/HtmlEscape'
        ? `${specifier}.js`
        : specifier
    return { ...next(path, context), format: 'module' }
  },
})
const { ProjectEditorModel } = await import('../../assets/Project/ProjectEditorModel.js')
const { ProjectEditorTextFieldModel } = await import(
  '../../assets/Project/ProjectEditorTextFieldModel.js'
)
globalThis.document = {
  createElement: () => ({
    textContent: '',
    get innerHTML() {
      return this.textContent
    },
  }),
}
const { ProjectEditorNavigation } = await import('../../assets/Project/ProjectEditorNavigation.js')
delete globalThis.document
hooks.deregister()

for (const method of ['PUT', 'DELETE']) {
  test(`${method} keeps the translation open on partial failure and closes after retry`, async (t) => {
    globalThis.document = {
      readyState: 'loading',
      addEventListener() {},
      getElementById: () => ({ dataset: { transError: 'Please retry' } }),
    }
    t.after(() => {
      delete globalThis.document
    })
    const fields = ['name', 'description'].map((key) => {
      const field = new ProjectEditorTextFieldModel(1, key, true, 'Original')
      field.setOnError(() => {})
      field.setText('Draft')
      return field
    })
    const editor = new ProjectEditorModel(1, fields)
    editor.setLanguage('fr')
    const close = t.mock.fn()
    editor.setOnClose(close)
    let retry = false
    const requests = t.mock.method(globalThis, 'fetch', async (url) => {
      if (!retry && url.endsWith('/description/fr')) {
        if (method === 'DELETE') throw new TypeError('Offline')
        return new Response(null, { status: 422 })
      }
      return new Response(null, { status: 204 })
    })
    const write = () =>
      method === 'PUT' ? editor.save() : editor.deleteTranslationResult({ isDenied: true })
    await write()
    assert.equal(requests.mock.calls[0].arguments[1].method, method)
    assert.equal(close.mock.callCount(), 0)
    assert.equal(fields[0].error, '')
    assert.equal(fields[1].error, 'Please retry')
    assert.equal(fields[1].text, 'Draft')

    retry = true
    await write()
    assert.equal(requests.mock.callCount(), method === 'PUT' ? 3 : 4)
    assert.equal(fields[1].error, '')
    assert.equal(close.mock.callCount(), 1)
  })
}

test('a partial write is not mistaken for saved text in another language or after a delete', async (t) => {
  globalThis.document = {
    readyState: 'loading',
    addEventListener() {},
    getElementById: () => ({ dataset: { transError: 'Please retry' } }),
  }
  t.after(() => {
    delete globalThis.document
  })
  const fields = ['name', 'description'].map((key) => {
    const field = new ProjectEditorTextFieldModel(1, key, true, 'Original')
    field.setOnError(() => {})
    field.setText('Draft')
    return field
  })
  const editor = new ProjectEditorModel(1, fields)
  editor.setLanguage('fr')
  editor.setOnClose(() => {})
  const requests = t.mock.method(globalThis, 'fetch', async (url) =>
    url.endsWith('/description/fr') ? new Response(null, { status: 422 }) : new Response(null),
  )
  const sent = () =>
    requests.mock.calls.map((call) => `${call.arguments[1].method} ${call.arguments[0]}`)

  await editor.save()
  editor.setLanguage('de')
  await editor.save()
  assert.deepEqual(sent().slice(2), [
    'PUT /api/projects/1/translation/name/de',
    'PUT /api/projects/1/translation/description/de',
  ])

  editor.setLanguage('fr')
  await editor.save()
  await editor.deleteTranslationResult({ isDenied: true })
  await editor.save()
  assert.deepEqual(sent().slice(8), [
    'PUT /api/projects/1/translation/name/fr',
    'PUT /api/projects/1/translation/description/fr',
  ])
})

function makeEditor(t) {
  globalThis.document = {
    readyState: 'loading',
    addEventListener() {},
    getElementById: () => ({ dataset: { transError: 'Please retry' } }),
    querySelector: () => null,
  }
  t.after(() => {
    delete globalThis.document
  })
  const field = new ProjectEditorTextFieldModel(1, 'name', true, 'Original')
  field.setOnError(() => {})
  field.setOnEnabled(() => {})
  field.setOnLoading(() => {})
  field.setOnTextChanged(() => {})
  t.mock.method(field.customTranslationApi, 'getCustomTranslation', (_id, language, success) => {
    success(`Saved ${language}`)
  })
  const editor = new ProjectEditorModel(1, [field])
  const close = t.mock.fn()
  editor.setOnClose(close)
  editor.setOnButtonEnabled(() => {})
  editor.setOnReload(t.mock.fn())
  editor.show('fr')
  return { editor, field, close }
}

for (const method of ['PUT', 'DELETE', 'Save with empty text']) {
  test(`stale ${method} success does not close or change a reopened editor`, async (t) => {
    const { editor, field, close } = makeEditor(t)
    const { promise, resolve } = Promise.withResolvers()
    t.mock.method(globalThis, 'fetch', () => promise)
    field.setText(method === 'Save with empty text' ? '' : 'French draft')
    const write =
      method === 'DELETE' ? editor.deleteTranslationResult({ isDenied: true }) : editor.save()
    editor.closeEditorResult({ isDenied: true })
    editor.show('de')
    field.setText('German draft')
    resolve(new Response(null, { status: 204 }))
    await write

    assert.equal(field.lastSavedText, 'Saved de')
    assert.equal(field.text, 'German draft')
    assert.equal(close.mock.callCount(), 1)
  })
}

test('a stale failed write cannot set an error in a reopened editor for the same language', async (t) => {
  const { editor, field, close } = makeEditor(t)
  const { promise, resolve } = Promise.withResolvers()
  t.mock.method(globalThis, 'fetch', () => promise)
  field.setText('French draft')
  const write = editor.save()
  editor.closeEditorResult({ isDenied: true })
  editor.show('fr')
  resolve(new Response(null, { status: 422 }))
  await write

  assert.equal(field.error, '')
  assert.equal(field.lastSavedText, 'Saved fr')
  assert.equal(close.mock.callCount(), 1)
})

test('switching languages during a save invalidates the old completion', async (t) => {
  const { editor, field, close } = makeEditor(t)
  const { promise, resolve } = Promise.withResolvers()
  t.mock.method(globalThis, 'fetch', () => promise)
  field.setText('French draft')
  const write = editor.save()
  editor.setLanguage('de')
  resolve(new Response(null, { status: 204 }))
  await write

  assert.equal(field.lastSavedText, '')
  assert.equal(close.mock.callCount(), 0)
})

test('a stale default save cannot reload a reopened default editor', async (t) => {
  const { editor, field } = makeEditor(t)
  editor.show('default')
  field.setText('Edited original')
  const { promise, resolve } = Promise.withResolvers()
  t.mock.method(globalThis, 'fetch', () => promise)
  const write = editor.save()
  editor.closeEditorResult({ isDenied: true })
  editor.show('default')
  resolve(new Response(null, { status: 204 }))
  await write

  assert.equal(editor.onReload.mock.callCount(), 0)
  assert.equal(field.lastSavedText, 'Original')
})

test('a write error being decoded cannot overwrite a reopened editor', async (t) => {
  const { editor, field } = makeEditor(t)
  const body = Promise.withResolvers()
  const decoding = Promise.withResolvers()
  const response = new Response(null, { status: 403 })
  t.mock.method(response, 'json', () => {
    decoding.resolve()
    return body.promise
  })
  t.mock.method(globalThis, 'fetch', async () => response)
  field.setText('French draft')
  const write = editor.save()
  await decoding.promise
  editor.closeEditorResult({ isDenied: true })
  editor.show('de')
  body.resolve({ error: { message: 'Email verification required.' } })
  await write

  assert.equal(field.error, '')
  assert.equal(field.lastSavedText, 'Saved de')
})

test('a default save without a login still redirects after reopening the editor', async (t) => {
  const { editor, field } = makeEditor(t)
  editor.loginUrl = '/base/app/login'
  globalThis.window = { location: { href: '' } }
  t.after(() => {
    delete globalThis.window
  })
  editor.show('default')
  field.setText('Edited original')
  const { promise, resolve } = Promise.withResolvers()
  t.mock.method(globalThis, 'fetch', () => promise)
  const write = editor.save()
  editor.closeEditorResult({ isDenied: true })
  editor.show('fr')
  resolve(new Response(null, { status: 401 }))
  await write

  assert.equal(window.location.href, '/base/app/login')
  assert.equal(editor.onReload.mock.callCount(), 0)
})

for (const method of ['PUT', 'DELETE']) {
  test(`a successful late ${method} refreshes translations after closing the editor`, async (t) => {
    const { editor, field, close } = makeEditor(t)
    const refresh = t.mock.fn()
    editor.onTranslationsChanged = refresh
    const { promise, resolve } = Promise.withResolvers()
    t.mock.method(globalThis, 'fetch', () => promise)
    field.setText('French draft')
    const write =
      method === 'DELETE' ? editor.deleteTranslationResult({ isDenied: true }) : editor.save()
    editor.closeEditorResult({ isDenied: true })
    assert.equal(refresh.mock.callCount(), 0)
    resolve(new Response(null, { status: 204 }))
    await write

    assert.equal(refresh.mock.callCount(), 1)
    assert.equal(close.mock.callCount(), 1)
    assert.equal(editor.onReload.mock.callCount(), 0)
  })
}

test('a late failed translation write does not refresh the closed editor', async (t) => {
  const { editor, field } = makeEditor(t)
  const refresh = t.mock.fn()
  editor.onTranslationsChanged = refresh
  const { promise, resolve } = Promise.withResolvers()
  t.mock.method(globalThis, 'fetch', () => promise)
  field.setText('French draft')
  const write = editor.save()
  editor.closeEditorResult({ isDenied: true })
  resolve(new Response(null, { status: 422 }))
  await write

  assert.equal(refresh.mock.callCount(), 0)
  assert.equal(field.error, '')
})

test('a partially successful late translation write refreshes the closed editor', async (t) => {
  const { editor, field } = makeEditor(t)
  const description = new ProjectEditorTextFieldModel(1, 'description', true, 'Original')
  description.setText('Translated description')
  editor.textFieldModels.push(description)
  const refresh = t.mock.fn()
  editor.onTranslationsChanged = refresh
  const saved = Promise.withResolvers()
  const failed = Promise.withResolvers()
  t.mock.method(globalThis, 'fetch', (url) =>
    url.includes('/name/') ? saved.promise : failed.promise,
  )
  field.setText('French draft')
  const write = editor.save()
  editor.closeEditorResult({ isDenied: true })
  saved.resolve(new Response(null, { status: 204 }))
  failed.resolve(new Response(null, { status: 422 }))
  await write

  assert.equal(refresh.mock.callCount(), 1)
  assert.equal(field.error, '')
})

test('a late default save reloads when the editor has closed', async (t) => {
  const { editor, field } = makeEditor(t)
  editor.show('default')
  field.setText('Edited original')
  const { promise, resolve } = Promise.withResolvers()
  t.mock.method(globalThis, 'fetch', () => promise)
  const write = editor.save()
  editor.closeEditorResult({ isDenied: true })
  assert.equal(editor.onReload.mock.callCount(), 0)
  resolve(new Response(null, { status: 204 }))
  await write

  assert.equal(editor.onReload.mock.callCount(), 1)
})

test('a late default save waits until the reopened editor closes before reloading', async (t) => {
  const { editor, field } = makeEditor(t)
  editor.show('default')
  field.setText('Edited original')
  const { promise, resolve } = Promise.withResolvers()
  t.mock.method(globalThis, 'fetch', () => promise)
  const write = editor.save()
  editor.closeEditorResult({ isDenied: true })
  editor.show('fr')
  field.setText('New draft')
  resolve(new Response(null, { status: 204 }))
  await write

  assert.equal(field.text, 'New draft')
  assert.equal(editor.onReload.mock.callCount(), 0)
  editor.closeEditorResult({ isDenied: true })
  assert.equal(editor.onReload.mock.callCount(), 1)
})

test('the late-write refresh replaces the older translation-list response', async (t) => {
  const { editor, field } = makeEditor(t)
  const list = { innerHTML: '', contains: () => false }
  const originalGetElementById = document.getElementById
  document.getElementById = (id) => {
    if (id === 'navigation-language-list') return list
    if (id === 'add-translation-button') return { addEventListener() {} }
    return originalGetElementById(id)
  }
  const navigation = new ProjectEditorNavigation(
    {
      dataset: {
        transDefault: 'Default',
        transEditDefault: 'Edit',
        transEditTranslation: 'Edit %language%',
      },
    },
    1,
    {},
  )
  const refresh = t.mock.method(navigation, 'getTranslations')
  editor.setOnTranslationsChanged(navigation.getTranslations)
  const olderList = Promise.withResolvers()
  const currentList = Promise.withResolvers()
  const writeResponse = Promise.withResolvers()
  let listRequests = 0
  t.mock.method(globalThis, 'fetch', (url) => {
    if (url.endsWith('/languages'))
      return ++listRequests === 1 ? olderList.promise : currentList.promise
    return writeResponse.promise
  })
  field.setText('French draft')
  const write = editor.save()
  editor.setOnClose(() => navigation.getTranslations())
  editor.closeEditorResult({ isDenied: true })
  const older = refresh.mock.calls[0].result
  writeResponse.resolve(new Response(null, { status: 204 }))
  await write
  assert.equal(listRequests, 2)
  currentList.resolve(Response.json(['fr']))
  await refresh.mock.calls[1].result
  olderList.resolve(Response.json([]))
  await older

  assert.match(list.innerHTML, /data-value="fr"/)
})

test('a late default save waits for another pending write before reloading the closed editor', async (t) => {
  const { editor, field } = makeEditor(t)
  editor.show('default')
  field.setText('Edited original')
  const defaultWrite = Promise.withResolvers()
  const translationWrite = Promise.withResolvers()
  t.mock.method(globalThis, 'fetch', (_url, options) =>
    options.method === 'PATCH' ? defaultWrite.promise : translationWrite.promise,
  )
  const first = editor.save()
  editor.closeEditorResult({ isDenied: true })
  editor.show('fr')
  field.setText('French draft')
  const second = editor.save()
  editor.closeEditorResult({ isDenied: true })
  defaultWrite.resolve(new Response(null, { status: 204 }))
  await first
  assert.equal(editor.onReload.mock.callCount(), 0)
  translationWrite.resolve(new Response(null, { status: 204 }))
  await second
  assert.equal(editor.onReload.mock.callCount(), 1)
})
