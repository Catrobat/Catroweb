// Links built in JavaScript on the studio page stay in the current flavor and below the base path.
export function studioPageUrl(path) {
  const { baseUrl = '', theme = 'app' } = document.getElementById('studio-header')?.dataset ?? {}

  return `${baseUrl}/${theme}${path}`
}
