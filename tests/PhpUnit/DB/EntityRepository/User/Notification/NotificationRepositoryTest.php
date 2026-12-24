<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\User\Notification;

use App\DB\Entity\User\Notifications\CatroNotification;
use App\DB\Entity\User\Notifications\StudioCommentNotification;
use App\DB\Entity\User\Notifications\StudioDeletionWarningNotification;
use App\DB\Entity\User\Notifications\StudioJoinRequestNotification;
use App\DB\Entity\User\Notifications\StudioProjectNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\Notification\NotificationRepository;
use App\Studio\StudioManager;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(NotificationRepository::class)]
final class NotificationRepositoryTest extends KernelTestCase
{
  public function testStudioTabListsAndCountsStudioDeletionWarnings(): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $repository = self::getContainer()->get(NotificationRepository::class);
    $this->assertInstanceOf(NotificationRepository::class, $repository);
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $user = $users->insertUser(['name' => 'warned'.uniqid()]);

    $warning = new StudioDeletionWarningNotification($user);
    $em->persist($warning);
    $em->persist(new CatroNotification($user, 'unrelated', 'unrelated'));
    $em->flush();

    $listed = $repository->getNotificationsPageData($user, 'studio', 20, null, null)['notifications'];
    $this->assertSame([$warning->getId()], array_map(static fn (CatroNotification $n): ?string => $n->getId(), $listed));

    $counts = $repository->getUnseenCounts($user);
    $this->assertSame(2, $counts['total']);
    $this->assertSame(1, $counts['studio']);
  }

  /**
   * @param list<class-string<CatroNotification>> $kept
   */
  #[DataProvider('provideStudioNotificationsGoWithWhatTheyAreAboutCases')]
  public function testStudioNotificationsGoWithWhatTheyAreAbout(string $deleted, array $kept): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $repository = self::getContainer()->get(NotificationRepository::class);
    $this->assertInstanceOf(NotificationRepository::class, $repository);
    $studios = self::getContainer()->get(StudioManager::class);
    $this->assertInstanceOf(StudioManager::class, $studios);
    $user_manager = self::getContainer()->get(UserManager::class);
    $this->assertInstanceOf(UserManager::class, $user_manager);
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $projects = self::getContainer()->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);
    $user = $users->insertUser(['name' => 'member'.uniqid()]);
    $person = $users->insertUser(['name' => 'person'.uniqid()]);
    $studio = $studios->createStudio($user, 'studio '.uniqid(), 'test');
    $project = $projects->insertProject(['name' => 'project '.uniqid(), 'owned by' => $user->getUsername()]);

    $em->persist(new StudioCommentNotification($user, $studio, $person));
    $em->persist(new StudioProjectNotification($user, $studio, $person, $project));
    $em->persist(new StudioJoinRequestNotification($user, $studio, $person, 'accepted'));
    $em->persist(new StudioDeletionWarningNotification($user, $studio));
    $em->flush();
    $em->clear();

    if ('studio' === $deleted) {
      $studio = $studios->findStudioById((string) $studio->getId());
      $this->assertNotNull($studio);
      $studios->deleteStudio($studio, $user);
    } else {
      $person = $em->find(User::class, $person->getId());
      $this->assertInstanceOf(User::class, $person);
      $user_manager->delete($person);
    }

    $em->clear();

    $listed = $repository->getNotificationsPageData($user, 'studio', 20, null, null)['notifications'];
    $this->assertEqualsCanonicalizing($kept, array_map(static fn (CatroNotification $n): string => $n::class, $listed));
    $counts = $repository->getUnseenCounts($user);
    $this->assertSame(count($kept), $counts['total']);
    $this->assertSame(count($kept), $counts['studio']);
    $this->assertSame(0, $counts['comment']);
  }

  /**
   * @return iterable<string, array{string, list<class-string<CatroNotification>>}>
   */
  public static function provideStudioNotificationsGoWithWhatTheyAreAboutCases(): iterable
  {
    yield 'the studio: only the warning about it stays' => ['studio', [StudioDeletionWarningNotification::class]];
    yield 'the person: an answer to a join request does not name its admin' => ['person', [StudioJoinRequestNotification::class, StudioDeletionWarningNotification::class]];
  }
}
