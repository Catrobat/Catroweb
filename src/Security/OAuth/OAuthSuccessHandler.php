<?php

declare(strict_types=1);

namespace App\Security\OAuth;

use App\DB\Entity\User\User;
use App\Security\Authentication\CookieService;
use App\Security\Authentication\JwtRefresh\RefreshTokenService;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

readonly class OAuthSuccessHandler implements AuthenticationSuccessHandlerInterface
{
  public function __construct(
    private CookieService $cookie_service,
    private JWTTokenManagerInterface $jwt_manager,
    private RefreshTokenService $refresh_token_service,
    private UrlGeneratorInterface $url_generator,
  ) {
  }

  #[\Override]
  public function onAuthenticationSuccess(Request $request, TokenInterface $token): RedirectResponse
  {
    $user = $token->getUser();
    if (!$user instanceof UserInterface) {
      throw new \LogicException('Authenticated token must contain a user.');
    }

    $refreshToken = $this->refresh_token_service->createRefreshTokenForUsername($user->getUserIdentifier());
    $refresh_token_value = $refreshToken->getRefreshToken();
    if (null === $refresh_token_value) {
      throw new \LogicException('Created refresh token must have a token string.');
    }

    $redirectUrl = ($user instanceof User && null === $user->getDateOfBirth())
      ? $this->url_generator->generate('complete_registration')
      : '/';
    $response = new RedirectResponse($redirectUrl);
    $response->headers->setCookie($this->cookie_service->createRefreshTokenCookie($refresh_token_value));
    $response->headers->setCookie($this->cookie_service->createBearerTokenCookie($this->jwt_manager->create($user)));

    return $response;
  }
}
