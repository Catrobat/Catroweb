<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security\OAuth;

use App\DB\Entity\User\User;
use App\Security\Authentication\CookieService;
use App\Security\Authentication\JwtRefresh\RefreshTokenService;
use App\Security\OAuth\OAuthSuccessHandler;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @internal
 */
#[CoversClass(OAuthSuccessHandler::class)]
final class OAuthSuccessHandlerTest extends TestCase
{
  #[Group('unit')]
  public function testOnAuthenticationSuccessRedirectsAndSetsCookies(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getUserIdentifier')->willReturn('alice');
    $user->method('getDateOfBirth')->willReturn(null);

    $token = $this->createStub(TokenInterface::class);
    $token->method('getUser')->willReturn($user);

    $refresh_token = $this->createStub(RefreshTokenInterface::class);
    $refresh_token->method('getRefreshToken')->willReturn('refresh-token-value');

    $refresh_token_service = $this->createMock(RefreshTokenService::class);
    $refresh_token_service
      ->expects($this->once())
      ->method('createRefreshTokenForUsername')
      ->with('alice')
      ->willReturn($refresh_token)
    ;

    $jwt_manager = $this->createMock(JWTTokenManagerInterface::class);
    $jwt_manager
      ->expects($this->once())
      ->method('create')
      ->with($user)
      ->willReturn('bearer-token-value')
    ;

    $refresh_cookie = Cookie::create('REFRESH_TOKEN', 'refresh-token-value');
    $bearer_cookie = Cookie::create('BEARER', 'bearer-token-value');

    $cookie_service = $this->createMock(CookieService::class);
    $cookie_service
      ->expects($this->once())
      ->method('createRefreshTokenCookie')
      ->with('refresh-token-value')
      ->willReturn($refresh_cookie)
    ;
    $cookie_service
      ->expects($this->once())
      ->method('createBearerTokenCookie')
      ->with('bearer-token-value')
      ->willReturn($bearer_cookie)
    ;

    $url_generator = $this->createMock(UrlGeneratorInterface::class);
    $url_generator
      ->expects($this->once())
      ->method('generate')
      ->with('complete_registration')
      ->willReturn('/complete-registration')
    ;

    $handler = new OAuthSuccessHandler(
      $cookie_service,
      $jwt_manager,
      $refresh_token_service,
      $url_generator,
    );

    $response = $handler->onAuthenticationSuccess(Request::create('/connect/google/check'), $token);

    $this->assertSame('/complete-registration', $response->getTargetUrl());
    $this->assertSame([$refresh_cookie, $bearer_cookie], $response->headers->getCookies());
  }

  #[Group('unit')]
  public function testOnAuthenticationSuccessThrowsLogicExceptionWhenTokenHasNoUser(): void
  {
    $token = $this->createStub(TokenInterface::class);
    $token->method('getUser')->willReturn(null);

    $refresh_token_service = $this->createMock(RefreshTokenService::class);
    $refresh_token_service->expects($this->never())->method('createRefreshTokenForUsername');

    $jwt_manager = $this->createMock(JWTTokenManagerInterface::class);
    $jwt_manager->expects($this->never())->method('create');

    $cookie_service = $this->createMock(CookieService::class);
    $cookie_service->expects($this->never())->method('createRefreshTokenCookie');
    $cookie_service->expects($this->never())->method('createBearerTokenCookie');

    $url_generator = $this->createMock(UrlGeneratorInterface::class);
    $url_generator->expects($this->never())->method('generate');

    $handler = new OAuthSuccessHandler(
      $cookie_service,
      $jwt_manager,
      $refresh_token_service,
      $url_generator,
    );

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('Authenticated token must contain a user.');

    $handler->onAuthenticationSuccess(Request::create('/connect/google/check'), $token);
  }

  #[Group('unit')]
  public function testOnAuthenticationSuccessThrowsLogicExceptionWhenRefreshTokenValueIsNull(): void
  {
    $user = $this->createStub(UserInterface::class);
    $user->method('getUserIdentifier')->willReturn('alice');

    $token = $this->createStub(TokenInterface::class);
    $token->method('getUser')->willReturn($user);

    $refresh_token = $this->createStub(RefreshTokenInterface::class);
    $refresh_token->method('getRefreshToken')->willReturn(null);

    $refresh_token_service = $this->createMock(RefreshTokenService::class);
    $refresh_token_service
      ->expects($this->once())
      ->method('createRefreshTokenForUsername')
      ->with('alice')
      ->willReturn($refresh_token)
    ;

    $jwt_manager = $this->createMock(JWTTokenManagerInterface::class);
    $jwt_manager->expects($this->never())->method('create');

    $cookie_service = $this->createMock(CookieService::class);
    $cookie_service->expects($this->never())->method('createRefreshTokenCookie');
    $cookie_service->expects($this->never())->method('createBearerTokenCookie');

    $url_generator = $this->createMock(UrlGeneratorInterface::class);
    $url_generator->expects($this->never())->method('generate');

    $handler = new OAuthSuccessHandler(
      $cookie_service,
      $jwt_manager,
      $refresh_token_service,
      $url_generator,
    );

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('Created refresh token must have a token string.');

    $handler->onAuthenticationSuccess(Request::create('/connect/google/check'), $token);
  }
}
