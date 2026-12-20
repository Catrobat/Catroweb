<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security\Authentication;

use App\Security\Authentication\CookieService;
use App\Security\Authentication\FormLoginSuccessHandler;
use App\Security\Authentication\JwtRefresh\RefreshTokenService;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\HttpUtils;

/**
 * @internal
 */
#[CoversClass(FormLoginSuccessHandler::class)]
final class FormLoginSuccessHandlerTest extends TestCase
{
  #[Group('unit')]
  public function testOnAuthenticationSuccessSetsJwtAndRefreshCookies(): void
  {
    $user = $this->createStub(UserInterface::class);
    $user->method('getUserIdentifier')->willReturn('alice');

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

    $handler = new FormLoginSuccessHandler(
      $cookie_service,
      $jwt_manager,
      $refresh_token_service,
      new HttpUtils(),
    );

    $response = $handler->onAuthenticationSuccess(Request::create('/login_check', 'POST'), $token);

    $this->assertInstanceOf(Response::class, $response);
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

    $handler = new FormLoginSuccessHandler(
      $cookie_service,
      $jwt_manager,
      $refresh_token_service,
      new HttpUtils(),
    );

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('Authenticated token must contain a user.');

    $handler->onAuthenticationSuccess(Request::create('/login_check', 'POST'), $token);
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

    $handler = new FormLoginSuccessHandler(
      $cookie_service,
      $jwt_manager,
      $refresh_token_service,
      new HttpUtils(),
    );

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('Created refresh token must have a token string.');

    $handler->onAuthenticationSuccess(Request::create('/login_check', 'POST'), $token);
  }
}
