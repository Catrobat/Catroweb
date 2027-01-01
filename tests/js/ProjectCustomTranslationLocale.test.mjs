import assert from 'node:assert/strict'
import test from 'node:test'
import { CustomTranslationApi } from '../../assets/Api/CustomTranslationApi.js'
import { ProjectCredits } from '../../assets/Project/ProjectCredits.js'
import { ProjectDescription } from '../../assets/Project/ProjectDescription.js'
import { ProjectName } from '../../assets/Project/ProjectName.js'

function createPage(t, locale, languages, fetchTranslation) {
  const original = ['Original name', 'Original description', 'Original credits']
  // The description and credits are set through innerText (it keeps line breaks)
  const multiline = (textContent) => ({
    textContent,
    set innerText(value) {
      this.textContent = value
    },
  })
  const elements = {
    name: { textContent: original[0] },
    description: multiline(original[1]),
    credits: multiline(original[2]),
    'description-credits-container': { offsetHeight: 100 },
    descriptionShowMoreToggle: { addEventListener() {} },
    descriptionShowMoreText: {},
  }
  globalThis.document = {
    querySelector: (selector) => elements[selector.slice(1)],
    getElementById: (id) => elements[id],
  }
  t.after(() => {
    delete globalThis.document
  })
  const requests = t.mock.method(globalThis, 'fetch', fetchTranslation)
  const api = (section) => new CustomTranslationApi(section, '/base', Promise.resolve(languages))
  const nameApi = api('name')
  const descriptionApi = api('description')
  const creditsApi = api('credit')
  ProjectName(1, locale, false, nameApi)
  ProjectDescription(1, locale, 'More', 'Less', false, descriptionApi)
  ProjectCredits(1, locale, false, creditsApi)
  return { elements, requests, original }
}

function translated(text) {
  return Response.json({ translation: text })
}

for (const [locale, regional] of [
  ['pt_BR', 'pt-BR'],
  ['pt_PT', 'pt-PT'],
  ['zh_CN', 'zh-CN'],
  ['zh_TW', 'zh-TW'],
]) {
  test(`${locale} prefers the full locale for the name, description and credits`, async (t) => {
    const base = locale.split('_')[0]
    const page = createPage(t, locale, [regional, base], async (url) =>
      translated(url.endsWith(`/${regional}`) ? 'Regional' : 'Base'),
    )
    await new Promise(setImmediate)
    assert.deepEqual(
      [
        page.elements.name.textContent,
        page.elements.description.textContent,
        page.elements.credits.textContent,
      ],
      ['Regional', 'Regional', 'Regional'],
    )
    assert.equal(page.requests.mock.callCount(), 3)
  })
}

test('a missing regional translation falls back to the base language for that field only', async (t) => {
  const page = createPage(t, 'pt_BR', ['pt-BR', 'pt'], async (url) => {
    if (url.endsWith('/description/pt-BR')) return new Response(null, { status: 404 })
    return translated(url.endsWith('/pt-BR') ? 'Regional' : 'Base')
  })
  await new Promise(setImmediate)
  assert.equal(page.elements.name.textContent, 'Regional')
  assert.equal(page.elements.description.textContent, 'Base')
  assert.equal(page.elements.credits.textContent, 'Regional')
  assert.equal(page.requests.mock.callCount(), 4)
})

test('de_DE uses the base translation when no regional translation is defined', async (t) => {
  const page = createPage(t, 'de_DE', ['de'], async () => translated('German'))
  await new Promise(setImmediate)
  assert.equal(page.elements.name.textContent, 'German')
  assert.equal(page.requests.mock.callCount(), 3)
  assert.ok(page.requests.mock.calls.every((call) => call.arguments[0].endsWith('/de')))
})

test('kab_KAB never looks up the unrelated Georgian language ka', async (t) => {
  const page = createPage(t, 'kab_KAB', ['ka'], async () => translated('Georgian'))
  await new Promise(setImmediate)
  assert.equal(page.requests.mock.callCount(), 0)
  assert.deepEqual(
    [
      page.elements.name.textContent,
      page.elements.description.textContent,
      page.elements.credits.textContent,
    ],
    page.original,
  )
})

test('a missing language list still allows a full-code lookup and a safe base fallback', async (t) => {
  const page = createPage(t, 'de_DE', null, async (url) =>
    url.endsWith('/de-DE') ? new Response(null, { status: 404 }) : translated('German'),
  )
  await new Promise(setImmediate)
  assert.equal(page.elements.name.textContent, 'German')
  assert.equal(page.requests.mock.callCount(), 6)
})

test('an error other than an unavailable locale keeps the original text', async (t) => {
  const page = createPage(
    t,
    'pt_BR',
    ['pt-BR', 'pt'],
    async () => new Response(null, { status: 500 }),
  )
  await new Promise(setImmediate)
  assert.equal(page.requests.mock.callCount(), 3)
  assert.ok(page.requests.mock.calls.every((call) => call.arguments[0].endsWith('/pt-BR')))
  assert.equal(page.elements.name.textContent, 'Original name')
})

test('the project editor exact-language API does not fall back to a different language', async (t) => {
  const api = new CustomTranslationApi('name', '/base', Promise.resolve(['pt-BR', 'pt']))
  const fetch = t.mock.method(globalThis, 'fetch', async () => new Response(null, { status: 404 }))
  const success = t.mock.fn()
  const error = t.mock.fn()
  await api.getCustomTranslation(1, 'pt-BR', success, error)
  assert.equal(fetch.mock.callCount(), 1)
  assert.equal(success.mock.callCount(), 0)
  assert.equal(error.mock.callCount(), 1)
})

test('a site-only region rejected by the API can fall back to the base language', async (t) => {
  const page = createPage(t, 'ha_HG', null, async (url) =>
    url.endsWith('/ha-HG') ? new Response(null, { status: 400 }) : translated('Hausa'),
  )
  await new Promise(setImmediate)
  assert.equal(page.elements.name.textContent, 'Hausa')
  assert.equal(page.requests.mock.callCount(), 6)
})

test('a base locale with no defined translation does not send repeated or unnecessary requests', async (t) => {
  const page = createPage(t, 'de', [], async () => translated('Unexpected'))
  await new Promise(setImmediate)
  assert.equal(page.requests.mock.callCount(), 0)
  assert.equal(page.elements.name.textContent, 'Original name')
})
