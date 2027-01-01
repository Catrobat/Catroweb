<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security\Authentication;

use App\Security\Authentication\LoginThrottlingAuthenticationFailureEventListener;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Response\JWTAuthenticationFailureResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;

/**
 * @internal
 */
#[CoversClass(LoginThrottlingAuthenticationFailureEventListener::class)]
final class LoginThrottlingAuthenticationFailureEventListenerTest extends TestCase
{
  #[Group('unit')]
  public function testThrottledLoginGetsAnErrorCodeAndKeepsItsStatusAndMessage(): void
  {
    $response = new JWTAuthenticationFailureResponse('Too many failed login attempts.');
    $event = new AuthenticationFailureEvent(new TooManyLoginAttemptsAuthenticationException(1), $response);

    (new LoginThrottlingAuthenticationFailureEventListener())($event);

    $this->assertSame(401, $response->getStatusCode());
    $this->assertSame([
      'error_code' => LoginThrottlingAuthenticationFailureEventListener::ERROR_CODE,
      'code' => 401,
      'message' => 'Too many failed login attempts.',
    ], json_decode((string) $response->getContent(), true));
  }

  #[Group('unit')]
  public function testWrongCredentialsAreNotModified(): void
  {
    $response = new JWTAuthenticationFailureResponse();
    $content = $response->getContent();
    $event = new AuthenticationFailureEvent(new BadCredentialsException(), $response);

    (new LoginThrottlingAuthenticationFailureEventListener())($event);

    $this->assertSame($content, $event->getResponse()?->getContent());
  }
}
