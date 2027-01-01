// A script added by a browser extension or app can fail to parse. The browser reports that on our page, with no
// file of ours in the stack. We never append script elements ourselves.
export function isInjectedScriptError(event) {
  const error = event.errors[0]
  return (
    error?.errorClass === 'SyntaxError' &&
    error.errorMessage.startsWith("Failed to execute 'appendChild' on 'Node'") &&
    !error.stacktrace.some((frame) => /^https?:/.test(frame.file))
  )
}
