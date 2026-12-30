import assert from 'node:assert/strict'
import { mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises'
import os from 'node:os'
import path from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'
import { purgeCssPlugin } from '../../vite/plugins.mjs'

const rootDir = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')

const escapeRegExp = (value) => value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')

const ruleBody = (css, selector) => {
  const match = css.match(new RegExp(`(?:^|[}\\s])${escapeRegExp(selector)}\\s*\\{([^}]*)\\}`))
  return match ? match[1] : null
}

async function runPurgeOnFixtures(t, files) {
  const tmpDir = await mkdtemp(path.join(os.tmpdir(), 'catroweb-purgecss-'))
  t.after(() => rm(tmpDir, { recursive: true, force: true }))

  const cssDir = path.join(tmpDir, 'css')
  await mkdir(cssDir, { recursive: true })
  await Promise.all(
    Object.entries(files).map(([name, content]) => writeFile(path.join(cssDir, name), content)),
  )

  const plugin = purgeCssPlugin({ rootDir })
  assert.equal(plugin.apply({ mode: 'production' }), 'build')
  assert.equal(plugin.apply({ mode: 'development' }), false)

  await plugin.writeBundle.call({ info() {} }, { dir: tmpDir })

  return Object.fromEntries(
    await Promise.all(
      Object.keys(files).map(async (name) => [
        name,
        await readFile(path.join(cssDir, name), 'utf8'),
      ]),
    ),
  )
}

test('production PurgeCSS keeps dynamic report status badge selectors', async (t) => {
  const reportsCss = await readFile(path.join(rootDir, 'assets/User/ReportsPage.css'), 'utf8')
  const purged = await runPurgeOnFixtures(t, {
    'ReportsPage.css': `${reportsCss}\n.report-badge-unused { color: red; }\n.purgecss-unused-sentinel { color: red; }\n`,
  })

  for (const status of ['pending', 'accepted', 'rejected']) {
    const body = ruleBody(purged['ReportsPage.css'], `.report-badge-${status}`)
    assert.ok(body, `.report-badge-${status} should survive PurgeCSS`)
    assert.match(body, /background-color:/)
    assert.match(body, /color:/)
  }

  assert.equal(ruleBody(purged['ReportsPage.css'], '.report-badge-unused'), null)
  assert.equal(ruleBody(purged['ReportsPage.css'], '.purgecss-unused-sentinel'), null)
})

test('production PurgeCSS keeps dynamic achievement popup selectors and animations', async (t) => {
  const achievementsCss = await readFile(path.join(rootDir, 'assets/User/Achievements.css'), 'utf8')
  const purged = await runPurgeOnFixtures(t, {
    'Achievements.css': `${achievementsCss}\n.achievement__badge__unused-sentinel { color: red; }\n.purgecss-unused-sentinel { color: red; }\n`,
  })

  for (const variant of ['tab', 'top', 'profile']) {
    assert.ok(
      ruleBody(purged['Achievements.css'], `.achievement__badge.achievement__badge--${variant}`),
      `.achievement__badge--${variant} should survive PurgeCSS`,
    )
  }

  const popupBadge = ruleBody(
    purged['Achievements.css'],
    '.achievement__badge.achievement__badge--popup',
  )
  assert.ok(popupBadge, '.achievement__badge--popup should survive PurgeCSS')
  assert.match(popupBadge, /animation-name:\s*zoom-in-down-animation/)

  const popupCoin = ruleBody(
    purged['Achievements.css'],
    '.achievement__badge__coin.achievement__badge__coin--popup',
  )
  assert.ok(popupCoin, '.achievement__badge__coin--popup should survive PurgeCSS')
  assert.match(popupCoin, /animation:\s*rotate-animation\b/)

  const popupBanner = ruleBody(
    purged['Achievements.css'],
    '.achievement__badge__banner.achievement__badge__banner--popup',
  )
  assert.ok(popupBanner, '.achievement__badge__banner--popup should survive PurgeCSS')
  assert.match(popupBanner, /animation-name:\s*fade-in-animation/)

  const popupBannerText = ruleBody(
    purged['Achievements.css'],
    '.achievement__badge__banner__text.achievement__badge__banner__text--popup',
  )
  assert.ok(popupBannerText, '.achievement__badge__banner__text--popup should survive PurgeCSS')
  assert.match(popupBannerText, /animation-name:\s*fade-in-animation/)

  for (const keyframe of ['zoom-in-down-animation', 'rotate-animation', 'fade-in-animation']) {
    assert.match(
      purged['Achievements.css'],
      new RegExp(`@keyframes\\s+${escapeRegExp(keyframe)}\\b`),
    )
  }

  assert.equal(ruleBody(purged['Achievements.css'], '.achievement__badge__unused-sentinel'), null)
  assert.equal(ruleBody(purged['Achievements.css'], '.purgecss-unused-sentinel'), null)
})
