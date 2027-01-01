import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import test from 'node:test'

const read = (directory, suffix) => {
  const root = new URL(`../../${directory}/`, import.meta.url)
  return readdirSync(root, { recursive: true })
    .filter((file) => file.endsWith(suffix))
    .map((file) => [file.replaceAll('\\', '/'), readFileSync(new URL(file, root), 'utf8')])
}

// A missing data-trans-* attribute is silent: the script falls back to its English text in every language.
test('templates set every translation their Stimulus controller reads', () => {
  const templates = read('templates', '.twig')
  const missing = []

  for (const [file, source] of read('assets/controllers', '_controller.js')) {
    const identifier = file.replace('_controller.js', '').replaceAll('/', '--').replaceAll('_', '-')
    const usage = new RegExp(`(?<![\\w-])${identifier}(?![\\w-])`)
    const markup = templates
      .filter(([, template]) => usage.test(template))
      .map(([, template]) => template)
      .join('\n')
    if (markup === '') continue

    for (const [, key] of source.matchAll(/this\.element\.dataset\.(trans\w+)/g)) {
      const attribute = `data-${key.replace(/[A-Z]/g, (c) => `-${c.toLowerCase()}`)}`
      if (!markup.includes(`${attribute}=`)) missing.push(`${identifier}: ${attribute}`)
    }
  }

  assert.deepEqual([...new Set(missing)], [])
})
