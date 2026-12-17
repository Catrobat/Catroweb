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

/**
 * @internal
 */
#[CoversClass(OAuthSuccessHandler::class)]
final class OAuthSuccessHandlerTest extends TestCase
{
  #[Group('unit')]
  public function testOnAuthenticationSuccessRedirectsWithoutCookiesWhenTokenUserIsNull(): void
  {
    $refresh_token_service = $this->createMock(RefreshTokenService::class);
    $refresh_token_service->expects($this->never())->method('createRefreshTokenForUsername');

    $jwt_manager = $this->createMock(JWTTokenManagerInterface::class);
    $jwt_manager->expects($this->never())->method('create');

    $handler = new OAuthSuccessHandler(
      $this->createStub(CookieService::class),
      $jwt_manager,
      $refresh_token_service,
      $this->createStub(UrlGeneratorInterface::class),
    );

    $token = $this->createStub(TokenInterface::class);
    $token->method('getUser')->willReturn(null);

    $response = $handler->onAuthenticationSuccess(Request::create('/app/login/check'), $token);
    $this->assertSame('/', $response->getTargetUrl());
    $this->assertSame([], $response->headers->getCookies());
  }

  #[Group('unit')]
  public function testOnAuthenticationSuccessSkipsNullRefreshTokenAndRedirectsToCompleteRegistration(): void
  {
    $user = new User();
    $user->setUsername('alice');

    $refresh_token = $this->createStub(RefreshTokenInterface::class);
    $refresh_token->method('getRefreshToken')->willReturn(null);

    $refresh_token_service = $this->createStub(RefreshTokenService::class);
    $refresh_token_service->method('createRefreshTokenForUsername')->willReturn($refresh_token);

    $jwt_manager = $this->createStub(JWTTokenManagerInterface::class);
    $jwt_manager->method('create')->willReturn('jwt-token');

    $cookie_service = $this->createMock(CookieService::class);
    $cookie_service->expects($this->never())->method('createRefreshTokenCookie');
    $cookie_service->expects($this->once())->method('createBearerTokenCookie')->willReturn(Cookie::create('BEARER', 'jwt-token'));

    $url_generator = $this->createMock(UrlGeneratorInterface::class);
    $url_generator->expects($this->once())->method('generate')->with('complete_registration')->willReturn('/app/complete-registration');

    $handler = new OAuthSuccessHandler(
      $cookie_service,
      $jwt_manager,
      $refresh_token_service,
      $url_generator,
    );

    $token = $this->createStub(TokenInterface::class);
    $token->method('getUser')->willReturn($user);

    $response = $handler->onAuthenticationSuccess(Request::create('/app/login/check'), $token);
    $this->assertSame('/app/complete-registration', $response->getTargetUrl());
    $this->assertCount(1, $response->headers->getCookies());
  }
}
