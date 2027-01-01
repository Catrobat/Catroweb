<?php

declare(strict_types=1);

namespace App\Security;

use App\DB\Entity\User\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;

class SuspendedUserChecker implements UserCheckerInterface
{
  public const string MESSAGE_KEY = 'error.account.suspended';
  public const string ERROR_CODE = 'account_suspended';

  public function __construct(
    private readonly RequestStack $request_stack,
  ) {
  }

  #[\Override]
  public function checkPreAuth(UserInterface $user): void
  {
    // Switched off in the admin UI: no sign-in at all, also not on the web.
    if ($user instanceof User && !$user->isEnabled()) {
      throw new DisabledException();
    }
  }

  /** Runs once the password, refresh token or provider sign-in has been accepted. */
  #[\Override]
  public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
  {
    if (!$user instanceof User || !$user->getProfileHidden()) {
      return;
    }

    // The web is open to suspended users so they can sign in, see their profile and submit appeals: the login form
    // (X-Auth-Mode: cookie), the way back from Google or Apple, and every page, which checks the BEARER cookie again.
    // AccountStateEventListener refuses their other changes.
    $request = $this->request_stack->getCurrentRequest();
    if (null !== $request
      && ('cookie' === $request->headers->get('X-Auth-Mode') || !str_starts_with(rawurldecode($request->getPathInfo()), '/api/'))) {
      return;
    }

    throw new CustomUserMessageAccountStatusException(self::MESSAGE_KEY);
  }

  /** Ends the open session of a disabled account. */
  #[AsEventListener]
  public function onSessionUserRefreshed(CheckRefreshedUserEvent $event): void
  {
    $user = $event->getRefreshedUser();
    if ($user instanceof User && !$user->isEnabled()) {
      $event->setUserChanged(true, new DisabledException());
    }
  }
}
