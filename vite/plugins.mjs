import { cp, readdir, writeFile } from 'node:fs/promises'
import path from 'node:path'
import { PurgeCSS } from 'purgecss'

// Copy static asset trees verbatim into the build output, preserving each
// source's subdirectory structure. Use for things Twig references directly via
// asset('images/...') — anything Vite doesn't see imported from JS/CSS.
//
// `dest` is resolved relative to build.outDir. Pass '../images' to land
// outside the build/ dir (e.g., public/images/).
export function staticCopy(targets, { rootDir }) {
  return {
    name: 'static-copy',
    apply: 'build',
    async writeBundle({ dir }) {
      await Promise.all(
        targets.map(({ src, dest }) =>
          cp(path.resolve(rootDir, src), path.resolve(dir, dest), {
            recursive: true,
            force: true,
          }),
        ),
      )
      this.info(`copied ${targets.length} static tree(s)`)
    },
  }
}

// PurgeCSS safelist mirrors the old webpack PurgeCSSPlugin 1:1 — these
// patterns are added by Twig conditionally, by JS at runtime, or by libraries
// (Bootstrap, SweetAlert, MDC), so they're never present in the static content
// scan.
const PURGE_SAFELIST = [
  /^swal2/,
  /^modal/,
  /^mdc/,
  /^data-bs-theme/,
  /^cookie-consent/,
  /^code-stats-row--level-/,
  /^cv-block--/,
  /^projects-list/,
  /^comment-/,
  /^remix-graph-/,
  /^notification-/,
  /^follower-/,
  /^following-/,
  /^studio-/,
  /^lazyload/,
  /^carousel/,
  // Synced docs HTML is rendered in PHP (DocsMarkdown), not in templates: its classes and Markdown's elements
  /^docs-/,
  /^search-docs__section$/,
  /^(table|thead|tbody|tr|th|td|pre|blockquote|img)$/,
  // Assembled dynamically in ReportsPage.js and AchievementBadge.js
  /^report-badge-(pending|accepted|rejected)$/,
  /^achievement__badge__(coin|banner|banner__text)--popup$/,
]

export function purgeCssPlugin({ rootDir }) {
  // PurgeCSS passes content patterns and CSS paths to fast-glob, which treats backslashes as escapes.
  const toGlobPath = (filePath) => filePath.replaceAll(path.sep, '/')

  return {
    name: 'purgecss-post',
    apply: ({ mode }) => mode === 'production' && 'build',
    enforce: 'post',
    async writeBundle({ dir }) {
      const cssDir = path.join(dir, 'css')
      const cssFiles = (await readdir(cssDir).catch(() => []))
        .filter((f) => f.endsWith('.css'))
        .map((f) => path.join(cssDir, f))
      if (cssFiles.length === 0) return

      const result = await new PurgeCSS().purge({
        content: [
          'templates/**/*.html.twig',
          'assets/**/*.js',
          // Classes used only inside inlined SVGs (achievement popup, badge stars)
          'assets/**/*.svg',
        ].map((pattern) => toGlobPath(path.resolve(rootDir, pattern))),
        css: cssFiles.map(toGlobPath),
        safelist: { standard: PURGE_SAFELIST },
        defaultExtractor: (content) => content.match(/[\w-/:]+(?<!:)/g) || [],
      })

      await Promise.all(result.map(({ file, css }) => (file ? writeFile(file, css) : null)))
      this.info(`purged ${result.length} CSS files`)
    },
  }
}

// Rollup dedupes pure-CSS entries that share content (theme .css files that
// all just @import 'pocketcode'). Wrapping each entry in a virtual JS module
// gives it its own chunk identity, so the manifest emits a unique entry per
// theme name. Caller spreads `.input` into rollupOptions.input.
export function cssEntryWrappers(entries, { rootDir }) {
  const PUBLIC = 'virtual-css-entry:'
  const VIRTUAL = `\0${PUBLIC}`

  return {
    plugin: {
      name: 'css-entry-wrappers',
      resolveId(id) {
        if (!id.startsWith(PUBLIC)) return null
        return VIRTUAL + id.slice(PUBLIC.length)
      },
      load(id) {
        if (!id.startsWith(VIRTUAL)) return null
        const target = entries[id.slice(VIRTUAL.length)]
        return target ? `import ${JSON.stringify(path.resolve(rootDir, target))}\n` : null
      },
    },
    input: Object.fromEntries(Object.keys(entries).map((name) => [name, PUBLIC + name])),
  }
}
