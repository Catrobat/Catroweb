<?php

declare(strict_types=1);

namespace App\Api\Services;

use App\DB\Entity\User\User;
use App\Security\Authentication\JwtRefresh\RefreshTokenService;
use App\Utils\RequestHelper;
use App\Utils\TimeUtils;
use Gesdinet\JWTRefreshTokenBundle\Generator\RefreshTokenGeneratorInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

class AuthenticationManager
{
  public function __construct(
    private readonly TokenStorageInterface $token_storage,
    private readonly JWTTokenManagerInterface $jwt_manager,
    private readonly RefreshTokenGeneratorInterface $refresh_token_generator,
    private readonly RefreshTokenManagerInterface $refresh_manager,
    protected RequestHelper $request_helper,
    #[Autowire('%env(int:REFRESH_TOKEN_TTL)%')]
    protected int $refresh_token_ttl,
  ) {
  }

  /** Only the firewall verifies tokens: without a security token nobody is signed in. */
  public function getAuthenticatedUser(): ?User
  {
    $user = $this->token_storage->getToken()?->getUser();

    return $user instanceof User ? $user : null;
  }

  public function createAuthenticationTokenFromUser(User $user): string
  {
    return $this->jwt_manager->create($user);
  }

  /** Ends the session of this client: used by the API logout and the web logout. */
  public function deleteRefreshToken(string $x_refresh): bool
  {
    // The request listener may have renewed the bearer cookie for this request; it must not reach the client.
    $request = $this->request_helper->getCurrentRequest();
    $request?->attributes->remove(RefreshTokenService::REFRESHED_BEARER_COOKIE_ATTRIBUTE);

    $refreshToken = $this->refresh_manager->get($x_refresh);
    if (null === $refreshToken) {
      // The web logout flow sends the sentinel value "cookie" in X-Refresh and lets the
      // server resolve the actual refresh token from the HttpOnly cookie.
      $refresh_token_cookie = $request?->cookies->get('REFRESH_TOKEN');
      if (\is_string($refresh_token_cookie) && '' !== $refresh_token_cookie) {
        $refreshToken = $this->refresh_manager->get($refresh_token_cookie);
      }
    }

    if (null === $refreshToken) {
      return false;
    }

    $this->refresh_manager->delete($refreshToken);

    return true;
  }

  public function createRefreshTokenByUser(User $user): string
  {
    $token = $this->refresh_token_generator->createForUserWithTtl($user, $this->refresh_token_ttl);
    $value = $token->getRefreshToken() ?? '';
    // App OAuth logins and sign-ups end here, not in the JWT success event: without this their last_login stays empty.
    $user->setLastLogin(TimeUtils::getDateTime());
    $this->refresh_manager->save($token); // flushes the user too

    return $value;
  }
}
