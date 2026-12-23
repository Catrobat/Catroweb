import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'
import { getPageLocales } from '../../assets/Components/PageLocale.js'

test('dates use the full selected language rather than the browser language', (t) => {
  const date = new Date('2026-04-03T12:00:00Z')
  globalThis.document = { documentElement: { lang: 'en-US' } }
  t.after(() => delete globalThis.document)

  const options = { day: '2-digit', month: '2-digit', year: '2-digit', timeZone: 'UTC' }
  assert.equal(date.toLocaleDateString(getPageLocales(), options), '04/03/26')
  document.documentElement.lang = 'en-GB'
  assert.equal(date.toLocaleDateString(getPageLocales(), options), '03/04/26')
  document.documentElement.lang = 'de-DE'
  assert.equal(date.toLocaleDateString(getPageLocales(), options), '03.04.26')
})

test('missing, invalid, and unsupported languages fall back to English', (t) => {
  globalThis.document = { documentElement: { lang: '' } }
  t.after(() => delete globalThis.document)
  assert.deepEqual(getPageLocales(), ['en'])
  document.documentElement.lang = 'kab-KAB'
  assert.deepEqual(getPageLocales(), ['en'])
  document.documentElement.lang = 'und'
  assert.equal(new Intl.DateTimeFormat(getPageLocales()).resolvedOptions().locale, 'en')
})

test('server-rendered project comments use the selected language', () => {
  const timestamp = '2026-04-03T12:00:00Z'
  const date = { textContent: timestamp }
  const read = (path) =>
    readFileSync(new URL(`../../assets/${path}`, import.meta.url), 'utf8')
      .replace(/^import .*$/gm, '')
      .replace(/^export /gm, '')
  const spinner = {
    style: {},
    classList: { add() {} },
    setAttribute() {},
    appendChild() {},
  }
  runInNewContext(
    `${read('Components/PageLocale.js')}\n${read('Project/ProjectComments.js')}\nProjectComments({})`,
    {
      document: {
        documentElement: { lang: 'de-DE' },
        querySelector: () => null,
        querySelectorAll: () => [],
        getElementsByClassName: () => [date],
        addEventListener() {},
        createElement: () => spinner,
        createElementNS: () => spinner,
      },
      window: { addEventListener() {} },
      sessionStorage: { getItem: () => null },
    },
  )
  assert.equal(date.textContent, new Date(timestamp).toLocaleString('de-DE'))
})
