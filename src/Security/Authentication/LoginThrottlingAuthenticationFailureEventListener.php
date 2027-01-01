<?php

declare(strict_types=1);

namespace App\Security\Authentication;

use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Response\JWTAuthenticationFailureResponse;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;

/**
 * A throttled login answers 401 like a wrong password; the error_code lets clients tell them apart.
 */
#[AsEventListener(event: 'lexik_jwt_authentication.on_authentication_failure')]
class LoginThrottlingAuthenticationFailureEventListener
{
  public const string ERROR_CODE = 'too_many_login_attempts';

  public function __invoke(AuthenticationFailureEvent $event): void
  {
    if (!$event->getException() instanceof TooManyLoginAttemptsAuthenticationException) {
      return;
    }

    $response = $event->getResponse();
    if ($response instanceof JWTAuthenticationFailureResponse) {
      // Keeps the status, the message and the headers.
      $response->setData(['error_code' => self::ERROR_CODE]);
    }
  }
}
