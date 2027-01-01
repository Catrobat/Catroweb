import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../Layout/Snackbar') {
      return {
        url: 'data:text/javascript,export const SnackbarDuration = {}; export function showSnackbar() {}',
        format: 'module',
        shortCircuit: true,
      }
    }
    return { ...next(specifier, context), format: 'module' }
  },
})
const { Translation } = await import('../../assets/Translate/Translation.js')
hooks.deregister()

function setup() {
  const translation = Object.create(Translation.prototype)
  translation.translatedByLineMap = { before: '', between: '', after: '' }
  translation.isSourceLanguageFirst = () => true
  const selects = []
  translation.createLanguageSelect = (value) => {
    const select = {
      value,
      isConnected: true,
      options: [],
      addEventListener(_name, listener) {
        this.change = listener
      },
    }
    selects.push(select)
    return select
  }
  const refresh = { style: {}, classList: { contains: () => true } }
  const field = () => ({ id: 'language', replaceChildren() {} })
  const pending = []
  translation.setTranslationCredit(
    { source_language: 'en', target_language: 'de' },
    {
      before: {},
      between: {},
      after: { nextElementSibling: refresh },
      firstLanguage: field(),
      secondLanguage: field(),
    },
    () => {
      const request = Promise.withResolvers()
      pending.push(request)
      return request.promise
    },
  )
  return { source: selects[0], target: selects[1], refresh, pending }
}

for (const side of ['source', 'target']) {
  test(`a failed refresh preserves a newer ${side} selection`, async () => {
    const state = setup()
    state.target.value = 'fr'
    state.refresh.onclick()
    state[side].value = 'es'
    state[side].change()
    state.pending[0].resolve()
    await state.pending[0].promise
    assert.equal(state[side].value, 'es')
    assert.equal(state.refresh.style.display, '')
  })
}

test('an unchanged failed refresh restores the displayed translation languages', async () => {
  const { source, target, refresh, pending } = setup()
  target.value = 'fr'
  refresh.onclick()
  pending[0].resolve()
  await pending[0].promise
  assert.equal(source.value, 'en')
  assert.equal(target.value, 'de')
  assert.equal(refresh.style.display, 'none')
})

test('an older refresh cannot reset selections while a newer refresh is pending', async () => {
  const { target, refresh, pending } = setup()
  target.value = 'fr'
  refresh.onclick()
  target.value = 'es'
  target.change()
  target.value = 'fr'
  target.change()
  refresh.onclick()
  pending[0].resolve()
  await pending[0].promise
  assert.equal(target.value, 'fr')
  pending[1].resolve()
  await pending[1].promise
  assert.equal(target.value, 'de')
})
