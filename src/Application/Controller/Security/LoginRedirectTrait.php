<?php

declare(strict_types=1);

namespace App\Application\Controller\Security;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/** For controllers of pages that need a login. */
trait LoginRedirectTrait
{
  /**
   * The login page reads this from the session and leads back to the requested page: the browser keeps the Referer of
   * the page before across a redirect, so without it the visitor would land there or on the home page.
   */
  protected function redirectToLogin(Request $request): RedirectResponse
  {
    $request->getSession()->set('catroweb_login_redirect', $request->getUri());

    return $this->redirectToRoute('login');
  }
}
