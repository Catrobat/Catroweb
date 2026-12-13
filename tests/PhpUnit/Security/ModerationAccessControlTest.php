<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Security;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\AccessMapInterface;

/**
 * The firewall itself must require an admin below /api/moderation/, so a new route there is covered whatever its method.
 *
 * @internal
 */
#[CoversNothing]
final class ModerationAccessControlTest extends KernelTestCase
{
  #[DataProvider('provideMethods')]
  public function testEveryMethodRequiresAnAdmin(string $method): void
  {
    $accessMap = self::getContainer()->get('security.access_map');
    \assert($accessMap instanceof AccessMapInterface);

    [$roles] = $accessMap->getPatterns(Request::create('/api/moderation/reports', $method));

    $this->assertSame(['ROLE_ADMIN'], $roles);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function provideMethods(): iterable
  {
    foreach (['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
      yield $method => [$method];
    }
  }
}
