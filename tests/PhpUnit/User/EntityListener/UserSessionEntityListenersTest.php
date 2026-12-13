<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User\EntityListener;

use App\Admin\Users\UserAdmin;
use App\DB\Entity\RefreshToken;
use App\DB\Entity\User\User;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\EntityListener\UserSessionEntityListeners;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Sonata\DoctrineORMAdminBundle\Datagrid\ProxyQuery;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(UserSessionEntityListeners::class)]
final class UserSessionEntityListenersTest extends KernelTestCase
{
  /**
   * @param \Closure(UserAdmin, User): mixed $action
   */
  #[DataProvider('provideAdminActionsThatEndTheSessions')]
  public function testAdminActionEndsTheSessionsOfTheAccount(\Closure $action): void
  {
    $user = $this->insertSignedInUser();
    $other = $this->insertSignedInUser();
    $name = $user->getUserIdentifier();

    $action($this->getAdmin(), $user);

    $this->assertSame(0, $this->countSessions($name));
    $this->assertSame(1, $this->countSessions($other->getUserIdentifier()));
  }

  /**
   * @return iterable<string, array{\Closure(UserAdmin, User): mixed}>
   */
  public static function provideAdminActionsThatEndTheSessions(): iterable
  {
    yield 'delete' => [static fn (UserAdmin $admin, User $user) => $admin->delete($user)];

    yield 'batch delete' => [static function (UserAdmin $admin, User $user): void {
      $query = $admin->createQuery();
      self::assertInstanceOf(ProxyQuery::class, $query);
      $query->getQueryBuilder()->andWhere($query->getRootAliases()[0].'.id = :id')->setParameter('id', $user->getId());
      $admin->getModelManager()->batchDelete(User::class, $query);
    }];

    yield 'rename' => [static function (UserAdmin $admin, User $user): void {
      $user->setUsername('renamed-'.uniqid());
      $admin->update($user);
    }];

    yield 'new password' => [static function (UserAdmin $admin, User $user): void {
      $user->setPlainPassword('NewPassword1');
      $admin->update($user);
    }];
  }

  public function testOtherAdminChangesKeepTheSessions(): void
  {
    $user = $this->insertSignedInUser();

    $user->setEmail(uniqid('new-').'@example.org');
    $user->setApproved(true);
    $this->getAdmin()->update($user);

    $this->assertSame(1, $this->countSessions($user->getUserIdentifier()));
  }

  private function insertSignedInUser(): User
  {
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $user = $users->insertUser(['name' => uniqid('user-')]);

    $entity_manager = $this->getEntityManager();
    $entity_manager->persist(RefreshToken::createForUserWithTtl(uniqid('token-', true), $user, 3600));
    $entity_manager->flush();

    return $user;
  }

  private function countSessions(string $username): int
  {
    return $this->getEntityManager()->getRepository(RefreshToken::class)->count(['username' => $username]);
  }

  private function getAdmin(): UserAdmin
  {
    $admin = self::getContainer()->get('admin.block.users.overview');
    $this->assertInstanceOf(UserAdmin::class, $admin);

    return $admin;
  }

  private function getEntityManager(): EntityManagerInterface
  {
    $entity_manager = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $entity_manager);

    return $entity_manager;
  }
}
