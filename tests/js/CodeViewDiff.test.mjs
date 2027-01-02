import assert from 'node:assert/strict'
import test from 'node:test'
import { compareCode } from '../../assets/Project/CodeViewDiff.js'

const brick = (type, text = '', rest = {}) => ({
  type,
  commented_out: false,
  parts: [{ kind: 'label', text: `${type} ${text}` }],
  bricks: null,
  sections: null,
  ...rest,
})
const loop = (text, bricks) => brick('Repeat', text, { sections: [{ parts: [], bricks }] })
const script = (...bricks) => brick('Start', '', { bricks })
const object = (name, scripts = [], rest = {}) => ({
  name,
  is_group: false,
  declarations: [],
  scripts,
  looks: [],
  sounds: [],
  children: null,
  ...rest,
})
const code = (...objects) => ({ declarations: [], scenes: [{ name: 'Scene', objects }] })

// "+" added, "-" removed, "~" changed, " " the same, and nested bricks in brackets
const SIGNS = { added: '+', removed: '-', changed: '~' }
const outline = (bricks) =>
  (bricks ?? []).map((item) => {
    const nested = item.bricks ?? item.sections?.flatMap((section) => section.bricks)
    const own = `${SIGNS[item.change?.kind] ?? ' '}${item.parts[0].text.trim()}`
    return nested?.length ? [own, outline(nested)] : own
  })
const objectsOf = (view, scene = 0) =>
  view.scenes[scene].objects.map(({ name, change }) => `${SIGNS[change?.kind] ?? ' '}${name}`)

function compareScripts(scripts, originals) {
  return outline(
    compareCode(code(object('Cat', scripts)), code(object('Cat', originals))).scenes[0].objects[0]
      .scripts,
  )
}

test('marks added, changed and removed bricks in place', () => {
  const merged = compareScripts(
    [script(brick('Show'), brick('Wait', '2'), brick('Jump'), brick('Hide'))],
    [script(brick('Show'), brick('Wait', '1'), brick('Hide'), brick('Stop'))],
  )
  assert.deepEqual(merged, [[' Start', [' Show', '~Wait 2', '+Jump', ' Hide', '-Stop']]])
})

test('a changed brick tells how it read before', () => {
  const view = compareCode(
    code(object('Cat', [script(brick('Wait', '2'))])),
    code(object('Cat', [script(brick('Wait', '1'))])),
  )
  assert.deepEqual(view.scenes[0].objects[0].scripts[0].bricks[0].change, {
    kind: 'changed',
    before: 'Wait 1',
  })
  assert.deepEqual(view.comparison, { added: 0, changed: 1, removed: 0 })
})

test('a disabled brick is changed but reads the same', () => {
  const view = compareCode(
    code(object('Cat', [script(brick('Wait', '1', { commented_out: true }))])),
    code(object('Cat', [script(brick('Wait', '1'))])),
  )
  assert.deepEqual(view.scenes[0].objects[0].scripts[0].bricks[0].change, { kind: 'changed' })
})

test('marks only the bricks that differ inside a loop', () => {
  assert.deepEqual(
    compareScripts(
      [script(loop('5', [brick('Show'), brick('Jump')]))],
      [script(loop('5', [brick('Show')]))],
    ),
    [[' Start', [[' Repeat 5', [' Show', '+Jump']]]]],
  )
  assert.deepEqual(
    compareScripts([script(loop('9', [brick('Show')]))], [script(loop('5', [brick('Show')]))]),
    [[' Start', [['~Repeat 9', [' Show']]]]],
  )
})

test('an added or removed script does not mark the scripts next to it', () => {
  const a = script(brick('Show'))
  const b = script(brick('Hide'))
  assert.deepEqual(compareScripts([a, b], [b]), [
    ['+Start', [' Show']],
    [' Start', [' Hide']],
  ])
  assert.deepEqual(compareScripts([b], [a, b]), [
    ['-Start', [' Show']],
    [' Start', [' Hide']],
  ])
})

test('matches objects by name, whatever their order', () => {
  const view = compareCode(
    code(object('Dog'), object('Hero', [script()]), object('Cat', [script()])),
    code(object('Cat'), object('Dog'), object('Tree')),
  )
  assert.deepEqual(objectsOf(view), [' Dog', '+Hero', '~Cat', '-Tree'])
  assert.deepEqual(view.comparison, { added: 1, changed: 1, removed: 1 })
})

test('a changed object in a group marks the group', () => {
  const group = (child) => object('Animals', [], { is_group: true, children: [child] })
  const view = compareCode(code(group(object('Cat', [script()]))), code(group(object('Cat', []))))
  assert.deepEqual(objectsOf(view), ['~Animals'])
  assert.equal(view.scenes[0].objects[0].children[0].change.kind, 'changed')
})

test('compares looks and sounds by name and file, not by the project in their URL', () => {
  const assets = (id, files) =>
    files.map(([name, file]) => ({ name, url: `/project-files/${id}/assets/images/${file}` }))
  const before = [
    ['a', 'a.png'],
    ['b', 'b.png'],
    ['gone', 'gone.png'],
  ]
  const view = compareCode(
    code(
      object('Cat', [], {
        looks: assets(2, [
          ['a', 'a.png'],
          ['b', 'b2.png'],
          ['c', 'c.png'],
        ]),
      }),
    ),
    code(object('Cat', [], { looks: assets(1, before) })),
  )
  assert.deepEqual(
    view.scenes[0].objects[0].looks.map(({ name, change }) => [name, change?.kind]),
    [
      ['a', undefined],
      ['b', 'changed'],
      ['c', 'added'],
      ['gone', 'removed'],
    ],
  )
})

test('matches scenes by name, but a single scene always', () => {
  const scene = (name, ...objects) => ({ name, objects })
  const renamed = compareCode({ scenes: [scene('Level', object('Cat'))] }, code(object('Cat')))
  assert.deepEqual(objectsOf(renamed), [' Cat'])

  const view = compareCode(
    { scenes: [scene('Level 1', object('Cat')), scene('Level 2', object('Dog'))] },
    { scenes: [scene('Intro', object('Title')), scene('Level 1', object('Cat'))] },
  )
  assert.deepEqual(
    view.scenes.map(({ name }, i) => [name, objectsOf(view, i)]),
    [
      ['Level 1', [' Cat']],
      ['Level 2', ['+Dog']],
      ['Intro', ['-Title']],
    ],
  )
})

test('ignores translation keys, and leaves them out of what was removed', () => {
  const say = (key, type = 'Say') =>
    brick(type, '', {
      parts: [{ kind: 'formula', text: "'Hi'", segments: [{ kind: 'string', text: "'Hi'", key }] }],
    })
  const same = compareCode(
    code(object('Cat', [script(say('k1'))])),
    code(object('Cat', [script(say('k2'))])),
  )
  assert.deepEqual(same.comparison, { added: 0, changed: 0, removed: 0 })

  const removed = compareCode(
    code(object('Cat', [script()])),
    code(
      object('Cat', [script(say('k2'), loop('1', [say('k3')]))]),
      object('Dog', [script(say('k4'))]),
    ),
  )
  assert.doesNotMatch(JSON.stringify(removed), /"key"/)
  assert.match(JSON.stringify(removed), /'Hi'/)
})

test('compares long scripts in a reasonable time', () => {
  const bricks = Array.from({ length: 3000 }, (_, i) => brick('Wait', String(i % 50)))
  const merged = compareScripts(
    [script(brick('Show'), ...bricks, brick('Hide'))],
    [script(...bricks)],
  )
  assert.deepEqual(
    merged[0][1].filter((item) => !item.startsWith(' ')),
    ['+Show', '+Hide'],
  )
})

test('aligns scripts that are too long for one table', () => {
  const bricks = Array.from({ length: 9000 }, (_, i) => brick('Wait', String(i % 50)))
  const remix = bricks.toSpliced(4500, 1, brick('Jump')).toSpliced(2000, 0, brick('Turn'))
  const merged = compareScripts(
    [script(brick('Show'), ...remix, brick('Hide'))],
    [script(...bricks)],
  )
  assert.deepEqual(
    merged[0][1].filter((item) => !item.startsWith(' ')),
    ['+Show', '+Turn', '-Wait 0', '+Jump', '+Hide'],
  )
})
