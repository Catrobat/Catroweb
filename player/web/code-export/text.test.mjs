// node --test web/code-export/text.test.mjs (the Player workflow): the text mode of the code view's export (text.mjs)
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { codeText, localize } from './text.mjs'

// share's test translations: the English cases of CodeViewLocalizerTest give what CodeViewLocalizer gives
const en = JSON.parse(
  readFileSync(
    new URL('../../../tests/TestData/CodeExport/strings/en.json', import.meta.url),
    'utf8',
  ),
)

test('a text without markers stays as it is', () => {
  assert.equal(localize('Cat 1 < 2', en), 'Cat 1 < 2')
})

test('strings, their format arguments and markers in arguments', () => {
  assert.equal(localize('\x01s:brick_wait\x02', en), 'Wait')
  assert.equal(localize('\x01s:x_label\x1f100\x02', en), 'X: 100')
  assert.equal(localize('touches \x01s:brick_wait\x02', en), 'touches Wait')
  assert.equal(localize('\x01s:x_label\x1f\x01s:brick_wait\x02\x02', en), 'X: Wait')
})

test('plurals by the English rules', () => {
  assert.equal(localize('\x01p:second_plural\x1f1\x02', en), 'second')
  assert.equal(localize('\x01p:second_plural\x1f2\x02', en), 'seconds')
  assert.equal(localize('\x01p:second_plural\x1f0\x02', en), 'seconds')
  assert.equal(localize('\x01p:no_such_plural\x1f3\x02', en), '3')
})

test('array items', () => {
  assert.equal(localize('\x01a:brick_stop_script_spinner\x1f1\x02', en), 'all scripts')
  assert.equal(localize('\x01a:brick_stop_script_spinner\x1f9\x02', en), '')
})

test('unknown names and stray control characters', () => {
  assert.equal(localize('\x01s:no_such_string\x02', en), 'no_such_string')
  assert.equal(localize('\x01s:constructor\x02', en), 'constructor')
  assert.equal(localize('a\x01b', en), 'ab')
})

test('format specifiers: by position, %% and %n, and one without an argument', () => {
  const table = { s: { swap: '%2$s, then %1$s', percent: '%1$d%%%nmore', two: '%s and %s' } }
  assert.equal(localize('\x01s:swap\x1fa\x1fb\x02', table), 'b, then a')
  assert.equal(localize('\x01s:percent\x1f5\x02', table), '5%\nmore')
  assert.equal(localize('\x01s:two\x1fone\x02', table), 'one and %s')
})

const table = {
  s: {
    global_vars_headline: 'Variables for all actors and objects',
    global_lists_headline: 'Lists for all actors and objects',
    multiplayer_vars_headline: 'Variables for connected devices',
    local_vars_headline: 'Variables for this actor or object only',
    local_lists_headline: 'Lists for this actor or object only',
    unknown: 'unknown',
    brick_when_started: 'When scene starts',
    brick_if_begin: 'If',
    brick_if_begin_second_part: 'is true then',
    brick_if_else: 'Else',
    brick_if_end: 'End if',
    brick_forever: 'Forever',
    brick_loop_end: 'End of loop',
    brick_hide: 'Hide',
    brick_note: 'Note',
    brick_wait: 'Wait',
  },
  p: { second_plural: { one: 'second', other: 'seconds' } },
}
const label = (name) => ({ kind: 'label', text: `\x01s:${name}\x02` })
const formula = (text) => ({ kind: 'formula', text })
const brick = (type, parts, more = {}) => ({ type, commented_out: false, parts, ...more })
const whenStarted = (more) => brick('StartScript', [label('brick_when_started')], more)
const commented = { commented_out: true }

test('the code as text: declarations, scenes, objects and groups, scripts and the bricks in them', () => {
  const second = { kind: 'label', text: '\x01p:second_plural\x1f1\x02' }
  const wait = brick('WaitBrick', [label('brick_wait'), formula('1'), second], commented)
  const ifElse = brick(
    'IfLogicBeginBrick',
    [label('brick_if_begin'), formula('"score" > 3'), label('brick_if_begin_second_part')],
    {
      sections: [
        { bricks: [brick('HideBrick', [label('brick_hide')])] },
        { parts: [label('brick_if_else')], bricks: [wait] },
        { parts: [label('brick_if_end')], bricks: [] },
      ],
    },
  )
  const unknown = { ...brick('SetLookBrick', []), category: 'unknown', error: 'E: x' }
  const background = { name: 'Background', scripts: [whenStarted({ bricks: [ifElse, unknown] })] }
  const group = { name: 'Enemies', scripts: [], group: [{ name: 'Enemy', scripts: [] }] }
  const code = {
    scenes: [{ name: 'Scene 1', objects: [background, group] }],
    symbols: [
      { id: 'v1', kind: 'variable', scope: 'project', name: 'score' },
      { id: 'm1', kind: 'variable', scope: 'multiplayer', name: 'players' },
      { id: 'l1', kind: 'list', scope: 'project', name: 'high scores' },
      { id: 'v2', kind: 'variable', scope: 'project', name: 'level' },
      { id: 'v3', kind: 'variable', scope: 'sprite-0', name: 'speed' },
      { id: 'v4', kind: 'variable', scope: 'sprite-2', name: 'lives' },
      { id: 'x', kind: 'sound', scope: 'project', name: 'not a variable or list' },
    ],
  }
  assert.equal(
    codeText(code, table),
    [
      'Variables for all actors and objects: "score", "level"',
      'Lists for all actors and objects: "high scores"',
      'Variables for connected devices: "players"',
      '',
      'scene "Scene 1"',
      '',
      'object "Background"',
      '  Variables for this actor or object only: "speed"',
      '',
      '  When scene starts',
      '    If "score" > 3 is true then',
      '      Hide',
      '    Else',
      '      // Wait 1 second',
      '    End if',
      '    unknown SetLookBrick (E: x)',
      '',
      'group "Enemies"',
      '',
      '  object "Enemy"',
      '    Variables for this actor or object only: "lives"',
      '',
    ].join('\n'),
  )
})

test('a commented-out loop, one line per brick, a brick without a text, and scenes one after another', () => {
  const hide = brick('HideBrick', [label('brick_hide')], commented)
  const forever = brick('ForeverBrick', [label('brick_forever')], {
    ...commented,
    sections: [{ bricks: [hide] }, { parts: [label('brick_loop_end')], bricks: [] }],
  })
  const note = brick('NoteBrick', [label('brick_note'), formula("'two\nlines'")])
  const empty = brick('WhenBrick', [{ kind: 'choice', text: '', missing: true }])
  const cat = {
    name: 'Cat',
    scripts: [
      whenStarted({ ...commented, bricks: [forever] }),
      whenStarted({ bricks: [note, empty] }),
    ],
  }
  const code = {
    scenes: [
      { name: 'Start', objects: [cat] },
      { name: 'End', objects: [] },
    ],
  }
  assert.equal(
    codeText(code, table),
    [
      'scene "Start"',
      '',
      'object "Cat"',
      '',
      '  // When scene starts',
      '    // Forever',
      '      // Hide',
      '    // End of loop',
      '',
      '  When scene starts',
      "    Note 'two\\nlines'",
      '    WhenBrick',
      '',
      'scene "End"',
      '',
    ].join('\n'),
  )
})
