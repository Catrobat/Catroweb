/**
 * Runs the action with the button disabled, so that a double click cannot send the same request twice.
 * The action has to return a promise that settles when the request is done.
 */
export async function withDisabledButton(button, action) {
  if (button.disabled) return

  button.disabled = true
  try {
    await action()
  } finally {
    button.disabled = false
  }
}
