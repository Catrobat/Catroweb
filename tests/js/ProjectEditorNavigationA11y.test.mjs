import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../Layout/TopBar') {
      return {
        url: `data:text/javascript,${encodeURIComponent(
          'export function showCustomTopBarTitle() {} export function showDefaultTopBarTitle() {}',
        )}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    const path = /^\.\.\/(Api|Security|Components)\//.test(specifier)
      ? `${specifier}.js`
      : specifier
    return { ...next(path, context), format: 'module' }
  },
})
const { ProjectEditorNavigation } = await import('../../assets/Project/ProjectEditorNavigation.js')
hooks.deregister()

function makeNavigation(t) {
  t.mock.method(globalThis, 'fetch', () => new Promise(() => {}))
  t.after(() => {
    delete globalThis.document
    delete globalThis.window
  })

  const body = { id: '', classList: { add() {}, remove() {} } }
  let onDocumentClick
  let onAddClick
  let closeEditor
  const navigationElement = { inert: false, classList: { add() {}, remove() {} } }
  const doc = {
    body,
    activeElement: body,
    readyState: 'complete',
    getElementById: (id) => elements[id] ?? rows[id] ?? null,
    addEventListener(type, listener) {
      if (type === 'click') onDocumentClick = listener
    },
  }
  const focusable = (id) => ({
    id,
    dataset: { value: id.slice(5, -7), language: id },
    focus() {
      // An inert element cannot take focus
      if (!navigationElement.inert) doc.activeElement = this
    },
  })
  let rows = {}
  let markup = ''
  const list = {
    // Like a browser, replacing the rows drops the focus to the body
    set innerHTML(html) {
      if (this.contains(doc.activeElement)) doc.activeElement = body
      rows = {}
      markup = html
      for (const [, id] of html.matchAll(/<button [^>]*id="([^"]+)"/g)) rows[id] = focusable(id)
    },
    get innerHTML() {
      return markup
    },
    contains: (element) => Object.values(rows).includes(element),
  }
  const elements = {
    'add-translation-button': {
      ...focusable('add-translation-button'),
      addEventListener(_type, listener) {
        onAddClick = listener
      },
    },
    'navigation-language-list': list,
    'edit-text-navigation': navigationElement,
    'edit-project-button': focusable('edit-project-button'),
  }
  globalThis.document = doc
  globalThis.window = {
    history: { pushState() {} },
    addEventListener() {},
    removeEventListener() {},
  }

  const navigation = new ProjectEditorNavigation(
    {
      dataset: {
        transDefault: 'Default',
        transEditDefault: 'Edit default',
        transEditTranslation: 'Edit %language%',
        transTranslationTitle: 'Translation %language%',
      },
    },
    '1',
    {
      show(onClose) {
        closeEditor = onClose
      },
    },
  )
  return {
    navigation,
    doc,
    list,
    focus: (id) => doc.getElementById(id).focus(),
    clickRow: (id) => onDocumentClick({ target: { closest: () => doc.getElementById(id) } }),
    clickAdd: () => onAddClick(),
    closeEditor: () => closeEditor(),
    navigationElement,
  }
}

test('every row is a real button with an accessible name', (t) => {
  const { navigation, list } = makeNavigation(t)
  navigation.showTranslations(['fr'])

  const buttons = [
    ...list.innerHTML.matchAll(/<button type="button" id="([^"]+)"[^>]* aria-label="([^"]+)"/g),
  ]
  assert.deepEqual(
    buttons.map(([, id, name]) => [id, name]),
    [
      ['edit-default-button', 'Edit default'],
      ['edit-fr-button', 'Edit fr'],
    ],
  )
})

test('opening the screen focuses the Default row', (t) => {
  const { navigation, doc } = makeNavigation(t)
  navigation.showTranslations(['fr'])
  navigation.show()

  assert.equal(doc.activeElement.id, 'edit-default-button')
})

test('a list that arrives after the screen opened keeps the focus on the row', (t) => {
  const { navigation, doc } = makeNavigation(t)
  navigation.showTranslations([])
  navigation.show()
  navigation.showTranslations(['fr'])

  assert.equal(doc.activeElement.id, 'edit-default-button')
})

test('redrawing the list keeps the focus on the focused language row', (t) => {
  const { navigation, doc, focus } = makeNavigation(t)
  navigation.showTranslations(['fr', 'de'])
  focus('edit-de-button')
  navigation.showTranslations(['fr', 'de'])

  assert.equal(doc.activeElement.id, 'edit-de-button')
})

test('a deleted language moves the focus to the Default row', (t) => {
  const { navigation, doc, focus } = makeNavigation(t)
  navigation.showTranslations(['fr', 'de'])
  focus('edit-de-button')
  navigation.showTranslations(['fr'])

  assert.equal(doc.activeElement.id, 'edit-default-button')
})

test('redrawing the list does not take the focus from outside of it', (t) => {
  const { navigation, doc } = makeNavigation(t)
  navigation.showTranslations(['fr'])
  navigation.showTranslations(['fr', 'de'])

  assert.equal(doc.activeElement, doc.body)
})

test('closing the screen returns the focus to the edit button', (t) => {
  const { navigation, doc } = makeNavigation(t)
  navigation.showTranslations(['fr'])
  navigation.show()
  navigation.popStateHandler()

  assert.equal(doc.activeElement.id, 'edit-project-button')
})

test('the list is inert while the text editor is open and not inert after returning', (t) => {
  const { navigation, clickRow, closeEditor, navigationElement } = makeNavigation(t)
  navigation.showTranslations(['fr'])
  navigation.show()
  assert.equal(navigationElement.inert, false)
  clickRow('edit-fr-button')
  assert.equal(navigationElement.inert, true)
  closeEditor()
  assert.equal(navigationElement.inert, false)
})

test('returning from the text editor focuses the row that was clicked', (t) => {
  const { navigation, doc, clickRow, closeEditor } = makeNavigation(t)
  navigation.showTranslations(['fr', 'de'])
  navigation.show()
  clickRow('edit-de-button')
  closeEditor()

  assert.equal(doc.activeElement.id, 'edit-de-button')
})

test('returning from the text editor after + focuses +', (t) => {
  const { navigation, doc, clickAdd, closeEditor } = makeNavigation(t)
  navigation.showTranslations(['fr'])
  navigation.show()
  clickAdd()
  closeEditor()

  assert.equal(doc.activeElement.id, 'add-translation-button')
})
