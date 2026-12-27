import { handleAccountState403 } from '../Security/AccountStateErrorHandler.js'

/**
 * Says why the API refused a change on the studio page. The account texts are on its header.
 *
 * @param {Response} response    - The fetch Response with status 403
 * @param {string}   fallbackMsg - The action's own message, for a 403 that is not about the account
 */
export function handleStudio403(response, fallbackMsg) {
  const header = document.getElementById('studio-header')
  return handleAccountState403(
    response,
    {
      unverified: header?.dataset.transAccountNotVerified,
      suspended: header?.dataset.transAccountSuspended,
    },
    fallbackMsg,
  )
}
