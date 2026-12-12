// The code view's export as plain text in English (export.mjs --text): a project's code as readable pseudocode made of
// Catroid's own texts, for places without share's code view, such as the job summary of a Catroid pull request that
// adds or changes a Catrobat Language Test. Its markers (CodeExport) resolve as share's CodeViewLocalizer resolves them
// for English, from the export's strings/en.json; scripts/check_code_text.py compares the two on Catroid's own tests.

// biome-ignore lint/suspicious/noControlCharactersInRegex: the markers are made of these control characters
const MARKER = /\x01([spa]):([^\x01\x02\x1f]*)((?:\x1f[^\x01\x02\x1f]*)*)\x02/g
// biome-ignore lint/suspicious/noControlCharactersInRegex: these control characters are what it takes out
const MARKER_CHARACTERS = /[\x01\x02\x1f]/g
const FORMAT = /%%|%n|%(\d+\$)?[-#+ 0,(]*\d*(?:\.\d+)?[a-zA-Z]/g
const PLURALS = new Intl.PluralRules('en')

// The declarations' headings of share's code view (CodeTreeBuilder): the project's global variables and lists first,
// then its multiplayer variables; each object's local variables and lists
const PROJECT_DECLARATIONS = [
  ['project', 'variable', '\x01s:global_vars_headline\x02'],
  ['project', 'list', '\x01s:global_lists_headline\x02'],
  ['multiplayer', 'variable', '\x01s:multiplayer_vars_headline\x02'],
]
const LOCAL_DECLARATIONS = [
  ['variable', '\x01s:local_vars_headline\x02'],
  ['list', '\x01s:local_lists_headline\x02'],
]
const UNKNOWN = '\x01s:unknown\x02'
const INDENT = '  '

/**
 * Catroid's English put into a text of the export, as CodeViewLocalizer::localize() does it: innermost marker first
 * (a format argument can be a marker itself), at most 10 rounds, then any stray control character taken out.
 */
export function localize(text, table) {
  if (!text.includes('\x01')) return text
  let localized = text
  for (let i = 0; i < 10 && localized.includes('\x01'); i++) {
    localized = localized.replace(MARKER, (_, kind, name, args) =>
      resolve(kind, name, args === '' ? [] : args.slice(1).split('\x1f'), table),
    )
  }
  return localized.replace(MARKER_CHARACTERS, '')
}

/** The project's code (the export's JSON) as text: its declarations, then each scene, object and script. */
export function codeText(code, table) {
  const text = (value) => oneLine(localize(String(value ?? ''), table))
  const symbols = symbolNames(code.symbols)
  const declare = (heading, names, pad) =>
    names ? [`${pad}${text(heading)}: ${names.map((name) => `"${text(name)}"`).join(', ')}`] : []
  const parts = (all) =>
    list(all)
      .map((part) => text(part.text))
      .filter((part) => part !== '')
      .join(' ')

  // A script or brick, the bricks in it one indent deeper, and an if's else and end or a loop's end at its own indent
  const brick = (one, depth) => {
    const pad = `${INDENT.repeat(depth)}${one.commented_out ? '// ' : ''}`
    const shown =
      'error' in one
        ? `${text(UNKNOWN)} ${text(one.type)} (${text(one.error)})`
        : parts(one.parts) || text(one.type)
    const lines = [`${pad}${shown}`]
    for (const child of list(one.bricks)) lines.push(...brick(child, depth + 1))
    for (const [i, section] of list(one.sections).entries()) {
      if (i > 0) lines.push(`${pad}${parts(section.parts)}`)
      for (const child of list(section.bricks)) lines.push(...brick(child, depth + 1))
    }
    return lines
  }

  // share's sprite-<n>: every object in the export's order, a group's members right after the group
  let sprite = 0
  const object = (one, depth) => {
    const pad = INDENT.repeat(depth)
    const scope = `sprite-${sprite++}`
    const lines = [`${pad}${Array.isArray(one.group) ? 'group' : 'object'} "${text(one.name)}"`]
    for (const [kind, heading] of LOCAL_DECLARATIONS) {
      lines.push(...declare(heading, symbols.get(`${scope} ${kind}`), `${pad}${INDENT}`))
    }
    for (const script of list(one.scripts)) lines.push('', ...brick(script, depth + 1))
    for (const member of list(one.group)) lines.push('', ...object(member, depth + 1))
    return lines
  }

  const lines = PROJECT_DECLARATIONS.flatMap(([scope, kind, heading]) =>
    declare(heading, symbols.get(`${scope} ${kind}`), ''),
  )
  if (lines.length > 0) lines.push('')
  for (const [i, scene] of list(code.scenes).entries()) {
    if (i > 0) lines.push('')
    lines.push(`scene "${text(scene.name)}"`)
    for (const one of list(scene.objects)) lines.push('', ...object(one, 0))
  }
  return `${lines.join('\n')}\n`
}

function resolve(kind, name, args, table) {
  if (kind === 'a') return own(own(table.a, name), integer(args[0])) ?? ''
  if (kind === 'p') {
    const quantity = integer(args[0])
    const forms = own(table.p, name)
    if (forms === undefined) return String(quantity)
    const form =
      own(forms, PLURALS.select(quantity)) ?? own(forms, 'other') ?? Object.values(forms)[0] ?? ''
    return format(form, [String(quantity)])
  }
  const string = own(table.s, name)
  return string === undefined ? name : format(string, args)
}

/** A translation's format specifiers filled in, in order or by their position (%2$s), as CodeViewLocalizer does. */
function format(text, args) {
  if (args.length === 0) return text
  let next = 0
  return text.replace(FORMAT, (specifier, position) => {
    if (specifier === '%%') return '%'
    if (specifier === '%n') return '\n'
    const index = position === undefined ? next++ : Number.parseInt(position, 10) - 1
    return args[index] ?? specifier
  })
}

/** The export's variable and list names by scope and kind, as CodeTreeBuilder::indexSymbols() takes them. */
function symbolNames(symbols) {
  const names = new Map()
  for (const { id, kind, scope, name } of list(symbols)) {
    if (typeof id !== 'string' || typeof scope !== 'string' || typeof name !== 'string') continue
    if (kind !== 'variable' && kind !== 'list') continue
    const key = `${scope} ${kind}`
    names.set(key, [...(names.get(key) ?? []), name])
  }
  return names
}

// A value of the translations, never one every object inherits (a string named "constructor")
const own = (object, key) =>
  object !== null && typeof object === 'object' && Object.hasOwn(object, key)
    ? object[key]
    : undefined

// PHP's (int) of a marker's argument: its leading digits, 0 without any
const integer = (value) => Number.parseInt(value ?? '0', 10) || 0

// The export's lists of objects, as CodeTreeBuilder::list() takes them
const list = (value) =>
  Array.isArray(value) ? value.filter((item) => item !== null && typeof item === 'object') : []

// One line per brick: a line break in a text (a note, a string in a formula) shows as \n
const oneLine = (text) => text.replace(/\r\n|[\r\n]/g, '\\n')
