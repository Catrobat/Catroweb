<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services;

use App\Api\Services\AuthenticationManager;
use App\DB\Entity\User\User;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Takes the service from the container, because the lifetime is wired there.
 *
 * @internal
 */
#[CoversClass(AuthenticationManager::class)]
final class AuthenticationManagerRefreshTokenTtlTest extends KernelTestCase
{
  /** API registration and app OAuth sign-in both issue their refresh token this way. */
  public function testRefreshTokenLastsForTheConfiguredRefreshTokenTtl(): void
  {
    $authentication_manager = self::getContainer()->get(AuthenticationManager::class);
    $this->assertInstanceOf(AuthenticationManager::class, $authentication_manager);
    $refresh_manager = self::getContainer()->get(RefreshTokenManagerInterface::class);
    $this->assertInstanceOf(RefreshTokenManagerInterface::class, $refresh_manager);
    $user = new User();
    $user->setUsername('refresh-token-ttl');

    $issued_from = time();
    $refresh_token = $refresh_manager->get($authentication_manager->createRefreshTokenByUser($user));
    $issued_until = time();

    $this->assertNotNull($refresh_token);
    $expires_at = $refresh_token->getValid()?->getTimestamp();
    $refresh_token_ttl = (int) $_ENV['REFRESH_TOKEN_TTL'];
    $this->assertGreaterThanOrEqual($issued_from + $refresh_token_ttl, $expires_at);
    $this->assertLessThanOrEqual($issued_until + $refresh_token_ttl, $expires_at);
  }
}
