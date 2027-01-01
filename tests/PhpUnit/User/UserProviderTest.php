<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User;

use App\DB\Entity\User\User;
use App\User\UserManager;
use App\User\UserProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

/**
 * @internal
 */
#[CoversClass(UserProvider::class)]
final class UserProviderTest extends TestCase
{
  public function testIdentifierLoading(): void
  {
    $user = $this->createStub(User::class);
    $user->method('isEnabled')->willReturn(true);
    $manager = $this->createMock(UserManager::class);
    $manager->expects($this->once())->method('findUserByUsernameOrEmail')->with('alice')->willReturn($user);
    self::assertSame($user, (new UserProvider($manager))->loadUserByIdentifier('alice'));
  }

  public function testMissingUserRejected(): void
  {
    $manager = $this->createStub(UserManager::class);
    $manager->method('findUserByUsernameOrEmail')->willReturn(null);
    $this->expectException(UserNotFoundException::class);
    (new UserProvider($manager))->loadUserByIdentifier('missing');
  }

  public function testDisabledUserRejected(): void
  {
    $user = $this->createStub(User::class);
    $user->method('isEnabled')->willReturn(false);
    $manager = $this->createStub(UserManager::class);
    $manager->method('findUserByUsernameOrEmail')->willReturn($user);
    $this->expectException(UserNotFoundException::class);
    (new UserProvider($manager))->loadUserByIdentifier('disabled');
  }
}
