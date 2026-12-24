<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User;

use App\DB\Entity\RefreshToken;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\UserRepository;
use App\Moderation\SuspendedEmails;
use App\Project\ProjectManager;
use App\User\UserManager;
use App\Utils\CanonicalFieldsUpdater;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use FOS\ElasticaBundle\Finder\TransformedFinder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * @internal
 */
#[CoversClass(UserManager::class)]
#[Group('unit')]
final class UserManagerTest extends TestCase
{
  public function testDeleteRevokesEveryRefreshTokenOfTheUsername(): void
  {
    $user = new User();
    $user->setUsername('alice');

    $query = $this->createMock(Query::class);
    $query->expects($this->once())->method('execute');
    $qb = $this->createMock(QueryBuilder::class);
    $qb->expects($this->once())->method('delete')->with(RefreshToken::class, 't')->willReturnSelf();
    $qb->expects($this->once())->method('where')->with('t.username = :username')->willReturnSelf();
    $qb->expects($this->once())->method('setParameter')->with('username', 'alice')->willReturnSelf();
    $qb->expects($this->once())->method('getQuery')->willReturn($query);
    $em = $this->createMock(EntityManagerInterface::class);
    $em->expects($this->once())->method('createQueryBuilder')->willReturn($qb);
    $em->expects($this->once())->method('remove')->with($user);
    $em->expects($this->once())->method('flush');

    $this->createManager($em)->delete($user);
  }

  /**
   * @param \Closure(User): void $prepare
   */
  #[DataProvider('provideAccounts')]
  public function testOnlyTheUserAndAdminsCanAccessAProfileThatIsNotPublic(\Closure $prepare, bool $is_public): void
  {
    $manager = $this->createManager();
    $user = self::createUser('user');
    $prepare($user);

    $this->assertSame($is_public, $manager->canAccessProfile($user, null), 'a guest');
    $this->assertSame($is_public, $manager->canAccessProfile($user, self::createUser('other')), 'another user');
    $this->assertTrue($manager->canAccessProfile($user, $user), 'the user');
    $this->assertTrue($manager->canAccessProfile($user, self::createUser('admin', 'ROLE_ADMIN')), 'an admin');
    $this->assertTrue($manager->canAccessProfile($user, self::createUser('super admin', 'ROLE_SUPER_ADMIN')), 'a super admin');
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

  #[DataProvider('provideEmptySearchQueries')]
  public function testEmptySearchTermsDoNotQueryElasticsearch(string $query): void
  {
    $finder = $this->createMock(TransformedFinder::class);
    $finder->expects($this->never())->method('find');
    $finder->expects($this->never())->method('findPaginated');
    $manager = $this->createManager(user_finder: $finder);

    $this->assertSame([], $manager->search($query));
    $this->assertSame(0, $manager->searchCount($query));
    $this->assertSame(['items' => [], 'has_more' => false], $manager->searchPage($query));
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function provideEmptySearchQueries(): iterable
  {
    yield 'empty' => [''];
    yield 'whitespace' => [" \t\n "];
    yield 'less than' => ['<'];
    yield 'greater than' => ['>'];
    yield 'removed characters and whitespace' => [" < \t >> \n"];
  }

  public function testSearchSkipsRemovedTermsAndPreservesRealTerms(): void
  {
    $finder = $this->createMock(TransformedFinder::class);
    $finder->expects($this->once())->method('find')->with($this->callback(static function (mixed $query): bool {
      return $query instanceof \Elastica\Query\BoolQuery
        && 'cat* jump*' === $query->toArray()['bool']['must'][0]['query_string']['query'];
    }), 10, ['from' => 0])->willReturn([]);

    $this->assertSame([], $this->createManager(user_finder: $finder)->search(" < cat \t > jump \n <> "));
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

  private function createManager(?EntityManagerInterface $entity_manager = null, ?TransformedFinder $user_finder = null): UserManager
  {
    return new UserManager(
      $this->createStub(CanonicalFieldsUpdater::class),
      $this->createStub(UserPasswordHasherInterface::class),
      $entity_manager ?? $this->createStub(EntityManagerInterface::class),
      $user_finder ?? $this->createStub(TransformedFinder::class),
      $this->createStub(ProjectManager::class),
      new UrlHelper(new RequestStack()),
      $this->createStub(UserRepository::class),
      $this->createStub(SuspendedEmails::class),
    );
  }
}
