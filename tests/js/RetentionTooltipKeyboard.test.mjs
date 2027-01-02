import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'
import { escapeAttr, escapeHtml } from '../../assets/Components/HtmlEscape.js'

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8')
const tooltip = 'Kept <safe> & "protected"'

for (const [path, declaration, name] of [
  ['assets/Project/ProjectList.js', 'export class ProjectList', 'ProjectList'],
  ['assets/controllers/project/browse_controller.js', 'export default class', 'Browse'],
]) {
  test(`${name} retention information is focusable and has an escaped accessible label`, () => {
    const source = read(path)
      .replace(/^import .*$/gm, '')
      .replace(declaration, `class ${name}`)
    const prototype = runInNewContext(`${source}\n${name}.prototype`, {
      Controller: class {},
      escapeAttr,
      escapeHtml,
    })
    const dataset = { transRetentionTooltipProtected: tooltip }
    const html = prototype._buildRetentionMeta.call({ element: { dataset } }, -1, null, dataset)
    assert.match(html, /class="retention-info-wrap" tabindex="0" role="note"/)
    assert.ok(html.includes(`aria-label="${escapeAttr(tooltip)}"`))
    assert.match(html, /retention-info-icon" aria-hidden="true"/)
  })
}

test('project detail retention information is keyboard focusable', () => {
  const source = read('assets/Project/ProjectPage.js')
  const functions = source.slice(
    source.indexOf('function retentionBadgeSpan'),
    source.indexOf('function renderTagsAndExtensions'),
  )
  const container = { removeAttribute() {}, classList: { add() {} } }
  runInNewContext(`${functions}\nrenderRetentionBadge({ retention_days: -1 })`, {
    document: { getElementById: () => container },
    projectElement: { dataset: { transRetentionTooltipProtected: tooltip } },
    RETENTION_PROTECTED: -1,
    escapeHtml,
  })
  assert.match(container.innerHTML, /class="retention-info-wrap" tabindex="0" role="note"/)
  assert.ok(container.innerHTML.includes(`aria-label="${escapeAttr(tooltip)}"`))
})

for (const event of ['focusin', 'pointerenter']) {
  test(`${event} aligns the tooltip to the viewport edge`, () => {
    const handlers = new Map()
    const classes = new Set()
    let left = 900
    const wrap = {
      querySelector: () => ({
        classList: { add: (c) => classes.add(c), remove: (c) => classes.delete(c) },
      }),
      getBoundingClientRect: () => ({ left }),
    }
    class Element {
      closest() {
        return wrap
      }
    }
    runInNewContext(read('assets/Components/RetentionTooltip.js'), {
      document: { addEventListener: (name, handler) => handlers.set(name, handler) },
      window: { innerWidth: 1000 },
      Element,
    })
    assert.equal(typeof handlers.get(event), 'function')
    handlers.get(event)({ target: new Element() })
    assert.equal(classes.has('align-right'), true)
    left = 100
    handlers.get(event)({ target: new Element() })
    assert.equal(classes.has('align-right'), false)
  })
}
