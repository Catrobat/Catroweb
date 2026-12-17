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
  public function testOnAuthenticationSuccessSkipsCookiesWhenTokenUserIsNull(): void
  {
    $refresh_token_service = $this->createMock(RefreshTokenService::class);
    $refresh_token_service->expects($this->never())->method('createRefreshTokenForUsername');

    $jwt_manager = $this->createMock(JWTTokenManagerInterface::class);
    $jwt_manager->expects($this->never())->method('create');

    $handler = new FormLoginSuccessHandler(
      $this->createStub(CookieService::class),
      $jwt_manager,
      $refresh_token_service,
      new HttpUtils(),
    );

    $token = $this->createStub(TokenInterface::class);
    $token->method('getUser')->willReturn(null);

    $response = $handler->onAuthenticationSuccess(Request::create('/app/login', 'POST'), $token);
    $this->assertInstanceOf(Response::class, $response);
    $this->assertSame([], $response->headers->getCookies());
  }

  #[Group('unit')]
  public function testOnAuthenticationSuccessSkipsNullRefreshTokenCookie(): void
  {
    $user = $this->createStub(UserInterface::class);
    $user->method('getUserIdentifier')->willReturn('alice');

    $refresh_token = $this->createStub(RefreshTokenInterface::class);
    $refresh_token->method('getRefreshToken')->willReturn(null);

    $refresh_token_service = $this->createStub(RefreshTokenService::class);
    $refresh_token_service->method('createRefreshTokenForUsername')->willReturn($refresh_token);

    $jwt_manager = $this->createStub(JWTTokenManagerInterface::class);
    $jwt_manager->method('create')->willReturn('jwt-token');

    $cookie_service = $this->createMock(CookieService::class);
    $cookie_service->expects($this->never())->method('createRefreshTokenCookie');
    $cookie_service->expects($this->once())->method('createBearerTokenCookie')->willReturn(Cookie::create('BEARER', 'jwt-token'));

    $handler = new FormLoginSuccessHandler(
      $cookie_service,
      $jwt_manager,
      $refresh_token_service,
      new HttpUtils(),
    );

    $token = $this->createStub(TokenInterface::class);
    $token->method('getUser')->willReturn($user);

    $response = $handler->onAuthenticationSuccess(Request::create('/app/login', 'POST'), $token);
    $this->assertInstanceOf(Response::class, $response);
    $this->assertCount(1, $response->headers->getCookies());
  }
}
