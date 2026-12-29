import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

// Static imports are dropped, dynamic ones are recorded instead of loaded.
const read = (path) =>
  readFileSync(new URL(`../../assets/${path}`, import.meta.url), 'utf8')
    .replace(/^import .*$/gm, '')
    .replace(/^export /gm, '')
    .replace(/\bimport\(/g, 'loadModule(')

for (const hasMenu of [true, false]) {
  test(`the top bar ${hasMenu ? 'loads' : 'does not load'} the menu on a page ${hasMenu ? 'with' : 'without'} one`, () => {
    const loaded = []
    const element = { addEventListener() {}, getAttribute() {}, dataset: {} }
    const hidden = hasMenu ? [] : ['#top-app-bar__options-menu']
    runInNewContext(read('Layout/TopBar.js'), {
      MDCTopAppBar: class {},
      URLSearchParams,
      document: { querySelector: (selector) => (hidden.includes(selector) ? null : element) },
      loadModule: (path) => loaded.push(path),
      sessionStorage: { removeItem() {} },
      window: { addEventListener() {}, location: { pathname: '/app/', search: '' } },
    })

    assert.deepEqual(loaded, hasMenu ? ['./TopBarMenu'] : [])
  })
}

for (const isMyProject of [true, false]) {
  test(`the project editor is ${isMyProject ? 'loaded for the owner' : 'not loaded for visitors'}`, () => {
    const loaded = []
    const [init] = read('Project/ProjectPage.js').match(
      /^function initEarlyComponents\(\) \{.*?^\}/ms,
    )
    runInNewContext(`${init}\ninitEarlyComponents()`, {
      AcceptLanguage: class {
        get() {}
      },
      document: { getElementById: () => null },
      fetch: () => new Promise(() => {}),
      isMyProject,
      loadModule: (path) => loaded.push(path),
    })

    assert.deepEqual(loaded, isMyProject ? ['./ProjectEditorSetup'] : [])
  })
}
