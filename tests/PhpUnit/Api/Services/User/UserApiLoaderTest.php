<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\User;

use App\Api\Services\User\UserApiLoader;
use App\DB\Entity\User\User;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(UserApiLoader::class)]
final class UserApiLoaderTest extends TestCase
{
  /**
   * @param \Closure(User): void $prepare
   */
  #[DataProvider('provideAccounts')]
  public function testOnlyTheUserAndAdminsCanAccessAProfileThatIsNotPublic(\Closure $prepare, bool $is_public): void
  {
    $loader = new UserApiLoader($this->createStub(UserManager::class), $this->createStub(EntityManagerInterface::class));
    $user = self::createUser('user');
    $prepare($user);

    $this->assertSame($is_public, $loader->canAccessProfile($user, null), 'a guest');
    $this->assertSame($is_public, $loader->canAccessProfile($user, self::createUser('other')), 'another user');
    $this->assertTrue($loader->canAccessProfile($user, $user), 'the user');
    $this->assertTrue($loader->canAccessProfile($user, self::createUser('admin', 'ROLE_ADMIN')), 'an admin');
    $this->assertTrue($loader->canAccessProfile($user, self::createUser('super admin', 'ROLE_SUPER_ADMIN')), 'a super admin');
  }

  /**
   * @return iterable<string, array{\Closure(User): void, bool}>
   */
  public static function provideAccounts(): iterable
  {
    yield 'ordinary' => [static function (User $user): void {
    }, true];
    yield 'minor with consent' => [static fn (User $user) => $user->setConsentStatus('granted'), true];
    yield 'minor waiting for consent' => [static fn (User $user) => $user->setConsentStatus('pending'), false];
    yield 'minor whose consent was revoked' => [static fn (User $user) => $user->setConsentStatus('revoked'), false];
    yield 'suspended' => [static fn (User $user) => $user->setProfileHidden(true), false];
    yield 'disabled' => [static fn (User $user) => $user->setEnabled(false), false];
    yield 'placeholder of a Scratch author' => [static function (User $user): void {
      $user->setEnabled(false);
      $user->setScratchUserId(1);
    }, true];
    yield 'suspended placeholder of a Scratch author' => [static function (User $user): void {
      $user->setEnabled(false);
      $user->setScratchUserId(1);
      $user->setProfileHidden(true);
    }, false];
  }

  private static function createUser(string $id, ?string $role = null): User
  {
    $user = new User();
    $user->setId($id);
    $user->setEnabled(true);
    if (null !== $role) {
      $user->addRole($role);
    }

    return $user;
  }
}
