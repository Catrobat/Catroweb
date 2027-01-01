export function getPageLocales() {
  const locale = document.documentElement?.lang || 'en'
  try {
    // Prefer the selected page language, with the site's default as a fallback.
    return Intl.getCanonicalLocales([locale, 'en'])
  } catch {
    return ['en']
  }
}
