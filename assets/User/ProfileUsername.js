/**
 * The username to send when the profile settings are saved, or undefined to leave it as it is.
 *
 * A text field drops line breaks from its value, so the form value of an untouched field can
 * differ from the username it was filled with. Either one counts as unchanged.
 *
 * @param {unknown} value the username in the form
 * @param {string} initialUsername the username the field was filled with
 * @returns {string|undefined}
 */
export function usernameToSave(value, initialUsername) {
  if (typeof value !== 'string') {
    return undefined
  }
  if (value === initialUsername || value === initialUsername.replace(/[\r\n]/g, '')) {
    return undefined
  }

  // The API refuses a username that starts or ends with whitespace,
  // and mobile keyboards often add a trailing space.
  return value.trim()
}
