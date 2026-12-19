<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Studio\EntityListener;

use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\User;
use App\Studio\EntityListener\StudioHandOverListener;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(StudioHandOverListener::class)]
final class StudioHandOverListenerTest extends KernelTestCase
{
  private EntityManagerInterface $entity_manager;

  #[\Override]
  protected function setUp(): void
  {
    $this->entity_manager = $this->service(EntityManagerInterface::class);
  }

  /**
   * The Sonata admin removes users like this, several of them before one flush.
   *
   * @param array<string, array{0: string, 1: string, 2: string, 3?: array<string, string>}> $members role, status, date of joining and account, by name
   * @param list<string>                                                                     $leaving
   * @param list<string>                                                                     $admins
   */
  #[DataProvider('provideDeletedAccounts')]
  public function testTheLongestStandingMemberTakesOver(array $members, array $leaving, array $admins): void
  {
    $studio = $this->insertStudio();
    $user_ids = [];
    foreach ($members as $name => $member) {
      $user_ids[$name] = $this->insertMember($studio, ...$member);
    }
    $this->entity_manager->flush();
    $this->entity_manager->clear();

    foreach ($leaving as $name) {
      $user = $this->entity_manager->find(User::class, $user_ids[$name]);
      $this->assertInstanceOf(User::class, $user);
      $this->entity_manager->remove($user);
    }
    $this->entity_manager->flush();
    $this->entity_manager->clear();

    $memberships = $this->entity_manager->getRepository(StudioUser::class)
      ->findBy(['studio' => $studio->getId(), 'role' => StudioUser::ROLE_ADMIN])
    ;
    $this->assertEqualsCanonicalizing(
      array_map(static fn (string $name): string => $user_ids[$name], $admins),
      array_map(static fn (StudioUser $membership): ?string => $membership->getUser()->getId(), $memberships),
    );
  }

  /**
   * @return iterable<string, array{array<string, array{0: string, 1: string, 2: string, 3?: array<string, string>}>, list<string>, list<string>}>
   */
  public static function provideDeletedAccounts(): iterable
  {
    $members = [
      'admin' => [StudioUser::ROLE_ADMIN, StudioUser::STATUS_ACTIVE, '2026-01-01'],
      'banned' => [StudioUser::ROLE_MEMBER, StudioUser::STATUS_BANNED, '2026-01-02'],
      'newer' => [StudioUser::ROLE_MEMBER, StudioUser::STATUS_ACTIVE, '2026-03-01'],
      'oldest' => [StudioUser::ROLE_MEMBER, StudioUser::STATUS_ACTIVE, '2026-02-01'],
    ];
    $second_admin = ['second admin' => [StudioUser::ROLE_ADMIN, StudioUser::STATUS_ACTIVE, '2026-04-01']];

    yield 'the last admin' => [$members, ['admin'], ['oldest']];

    yield 'one of two admins' => [$members + $second_admin, ['admin'], ['second admin']];

    yield 'both admins' => [$members + $second_admin, ['admin', 'second admin'], ['oldest']];

    yield 'a member' => [$members, ['oldest'], ['admin']];

    yield 'the last admin, then the one who took over' => [$members, ['admin', 'oldest'], ['newer']];

    yield 'the member who would take over, then the last admin' => [$members, ['oldest', 'admin'], ['newer']];

    yield 'the last admin, with members who cannot use their account' => [$members + [
      'disabled' => [StudioUser::ROLE_MEMBER, StudioUser::STATUS_ACTIVE, '2026-01-03', ['enabled' => 'false']],
      'suspended' => [StudioUser::ROLE_MEMBER, StudioUser::STATUS_ACTIVE, '2026-01-04', ['profile_hidden' => 'true']],
      'waiting for consent' => [StudioUser::ROLE_MEMBER, StudioUser::STATUS_ACTIVE, '2026-01-05', ['consent_status' => 'pending']],
      'without consent' => [StudioUser::ROLE_MEMBER, StudioUser::STATUS_ACTIVE, '2026-01-06', ['consent_status' => 'revoked']],
    ], ['admin'], ['oldest']];

    yield 'everyone who could take over' => [$members, ['admin', 'oldest', 'newer'], []];
  }

  private function insertStudio(): Studio
  {
    $studio = new Studio()
      ->setName('Studio '.bin2hex(random_bytes(6)))
      ->setDescription('')
      ->setCreatedOn(new \DateTime())
    ;
    $this->entity_manager->persist($studio);

    return $studio;
  }

  /**
   * @param array<string, string> $account
   */
  private function insertMember(Studio $studio, string $role, string $status, string $created_on, array $account = []): string
  {
    $user = $this->service(UserDataFixtures::class)->insertUser(['name' => 'user'.bin2hex(random_bytes(6))] + $account);
    $this->entity_manager->persist(new StudioUser()
      ->setStudio($studio)
      ->setUser($user)
      ->setRole($role)
      ->setStatus($status)
      ->setCreatedOn(new \DateTime($created_on)));

    return (string) $user->getId();
  }

  /**
   * @template T of object
   *
   * @param class-string<T> $class
   *
   * @return T
   */
  private function service(string $class): object
  {
    $service = self::getContainer()->get($class);
    $this->assertInstanceOf($class, $service);

    return $service;
  }
}
