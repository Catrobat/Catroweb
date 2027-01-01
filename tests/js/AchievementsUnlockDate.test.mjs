import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const mocks = new Map([
  ['external-svg-loader', ''],
  [
    '../Api/ApiHelper',
    'export class ApiFetch { run() { return Promise.resolve(window.achievements) } }',
  ],
  ['../Layout/BadgeCache', 'export function clearSidebarBadge() {}'],
  ['../Layout/Snackbar', 'export const SnackbarDuration = {}; export function showSnackbar() {}'],
  ['./AchievementBadge', 'export function achievementBadgeHtml() { return "" }'],
  ['../Components/TabBar', ''],
])

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (mocks.has(specifier) || specifier.endsWith('.css')) {
      return {
        url: `data:text/javascript,${encodeURIComponent(mocks.get(specifier) ?? '')}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    return next(specifier.startsWith('../Components/') ? `${specifier}.js` : specifier, context)
  },
})

let start
globalThis.document = {
  addEventListener(_event, callback) {
    start = callback
  },
}
await import('../../assets/User/AchievementsPage.js')
delete globalThis.document
hooks.deregister()

async function renderNewestAchievement(t, language, unlockedAt) {
  let section
  const tabBar = {
    parentNode: {
      insertBefore: (element) => {
        section = element
      },
    },
  }
  const page = { dataset: { transXOutOfY: '', transMostRecentTitle: '' } }
  globalThis.document = {
    documentElement: { lang: language },
    querySelector: (selector) => (selector === 'md-tabs' ? tabBar : page),
    querySelectorAll: () => [],
    getElementById: () => null,
    createElement: () => ({}),
  }
  globalThis.window = {
    achievements: {
      most_recent: { description: '' },
      most_recent_unlocked_at: unlockedAt,
    },
  }
  t.after(() => {
    delete globalThis.document
    delete globalThis.window
  })

  start()
  await new Promise(setImmediate)
  return section.innerHTML
}

test('the unlock date is written in the language of the page', async (t) => {
  assert.match(await renderNewestAchievement(t, 'en', '2021-05-05'), />May 5, 2021</)
  assert.match(await renderNewestAchievement(t, 'de-DE', '2021-05-05'), />5\. Mai 2021</)
})

test('the unlock date keeps its day west of UTC', async (t) => {
  const timeZone = process.env.TZ
  process.env.TZ = 'America/Los_Angeles'
  t.after(() => {
    if (timeZone === undefined) delete process.env.TZ
    else process.env.TZ = timeZone
  })

  assert.match(await renderNewestAchievement(t, 'en', '2021-01-01'), />Jan 1, 2021</)
})

test('no date is written when the API sends none', async (t) => {
  const html = await renderNewestAchievement(t, 'en', null)
  assert.doesNotMatch(html, /Invalid Date|null|1970/)
})
