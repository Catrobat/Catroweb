export function deleteCookie(cname, path) {
  document.cookie =
    cname +
    '=;' +
    'expires=Thu, 01 Jan 1970 00:00:01 GMT;' +
    'path=' +
    (path && path !== '' ? path : '/') +
    ';'
}

function safeDecode(value) {
  try {
    return decodeURIComponent(value)
  } catch {
    // Not valid percent-encoding (e.g. a literal "%" set by another script): keep the raw value.
    return value
  }
}

export function getCookie(cname) {
  const name = `${cname}=`
  // Split first, decode each value on its own: decoding the whole header would turn an
  // encoded ";" into a separator, and one malformed cookie would make every lookup throw.
  const ca = document.cookie.split(';')
  for (let i = 0; i < ca.length; i++) {
    const c = ca[i].trimStart()
    if (c.startsWith(name)) {
      return safeDecode(c.substring(name.length))
    }
  }
  return null
}

export function setCookie(name, value, expires, path) {
  let cookie = `${name}=${encodeURIComponent(value)}`
  if (expires) {
    cookie += `;expires=${expires}`
  }
  cookie += `;path=${path && path !== '' ? path : '/'}`
  document.cookie = cookie
}
