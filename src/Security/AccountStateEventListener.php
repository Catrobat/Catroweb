<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\Exceptions\ApiErrorResponse;
use App\DB\Entity\User\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

#[AsEventListener(event: KernelEvents::REQUEST, priority: -10)]
class AccountStateEventListener
{
  /** @var array<array{pattern: string, methods?: list<string>}> */
  private const array EXEMPT_RULES = [
    ['pattern' => '#^/api/authentication#'],
    // Signing in, like the routes above; suspended accounts are refused by RestoreCredentialService itself.
    ['pattern' => '#^/api/restore-credentials/#'],
    ['pattern' => '#^/api/users/?$#', 'methods' => ['POST']],
    ['pattern' => '#^/api/users/reset-password#'],
    ['pattern' => '#^/api/(projects|comments|users|studios)/[^/]+/appeal$#'],
  ];

  public function __construct(
    private readonly TokenStorageInterface $token_storage,
  ) {
  }

  public function __invoke(RequestEvent $event): void
  {
    $request = $event->getRequest();
    // Same normalised path as the router.
    $path = rawurldecode($request->getPathInfo());

    if (!str_starts_with($path, '/api/')) {
      return;
    }

    $method = $request->getMethod();
    if (\in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
      return;
    }

    foreach (self::EXEMPT_RULES as $rule) {
      if (preg_match($rule['pattern'], $path) && (!isset($rule['methods']) || \in_array($method, $rule['methods'], true))) {
        return;
      }
    }

    $token = $this->token_storage->getToken();
    if (!$token instanceof \Symfony\Component\Security\Core\Authentication\Token\TokenInterface) {
      return;
    }

    $user = $token->getUser();
    if (!$user instanceof User) {
      return;
    }

    // Unverified or unregistered users fix their email or birth date here; suspended users may not.
    $self_update = 'PATCH' === $method && 1 === preg_match('#^/api/users/me/?$#', $path);
    // Minors waiting for parental consent may still like projects.
    $reaction = 1 === preg_match('#^/api/projects/[^/]+/reaction#', $path);

    if (!$self_update && null === $user->getDateOfBirth()) {
      $event->setResponse(ApiErrorResponse::create(
        Response::HTTP_FORBIDDEN,
        'forbidden',
        'Please complete your registration.'
      ));

      return;
    }

    if (!$self_update && !$user->isVerified()) {
      $event->setResponse(ApiErrorResponse::create(
        Response::HTTP_FORBIDDEN,
        'forbidden',
        'Email verification required.'
      ));

      return;
    }

    if (!$self_update && !$reaction && in_array($user->getConsentStatus(), ['pending', 'revoked'], true)) {
      $event->setResponse(ApiErrorResponse::create(
        Response::HTTP_FORBIDDEN,
        'forbidden',
        'Parental consent is required for users under 14.'
      ));

      return;
    }

    if ($user->getProfileHidden()) {
      $event->setResponse(ApiErrorResponse::create(
        Response::HTTP_FORBIDDEN,
        'forbidden',
        'Your account has been suspended.'
      ));
    }
  }
}
