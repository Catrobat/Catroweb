// Warns when a page loads more than its gzip limit. Run it after a production build (npx vite build).
//
// Counts what the browser needs before the page works: the entry, its static imports and their styles.
// Dynamic imports are left out, they load on demand. If the growth is intended, raise the limit.

import { readFile } from 'node:fs/promises'
import path from 'node:path'
import { gzipSync } from 'node:zlib'

const BUILD_DIR = path.resolve('public/build')
const LIMITS_KB = {
  base_layout: 85,
  project_page: 140,
}

const manifest = JSON.parse(await readFile(path.join(BUILD_DIR, '.vite/manifest.json'), 'utf8'))

function filesOf(key, visited = new Set(), files = new Set()) {
  if (visited.has(key)) return files

  visited.add(key)
  const { file, css = [], imports = [] } = manifest[key]
  for (const name of [file, ...css]) files.add(name)
  for (const name of imports) filesOf(name, visited, files)
  return files
}

for (const [entry, limit] of Object.entries(LIMITS_KB)) {
  const key = Object.keys(manifest).find((k) => manifest[k].isEntry && manifest[k].name === entry)
  if (!key) throw new Error(`${entry} is not in the Vite manifest`)

  let bytes = 0
  for (const file of filesOf(key)) {
    bytes += gzipSync(await readFile(path.join(BUILD_DIR, file))).length
  }
  const size = `${entry}: ${(bytes / 1000).toFixed(1)} kB gzip, limit ${limit} kB`
  console.log(bytes > limit * 1000 ? `::warning title=Bundle size::${size}` : size)
}
