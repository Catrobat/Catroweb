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
    if (!$user instanceof User) {
      return;
    }

    // Switched off in the admin UI: no sign-in at all, also not on the web.
    if (!$user->isEnabled()) {
      throw new DisabledException();
    }

    if (!$user->getProfileHidden()) {
      return;
    }

    // Web form login (X-Auth-Mode: cookie) is allowed so suspended users
    // can still access their profile and submit appeals.
    $request = $this->request_stack->getCurrentRequest();
    if (null !== $request && 'cookie' === $request->headers->get('X-Auth-Mode')) {
      return;
    }

    throw new CustomUserMessageAccountStatusException(self::MESSAGE_KEY);
  }

  #[\Override]
  public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
  {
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
