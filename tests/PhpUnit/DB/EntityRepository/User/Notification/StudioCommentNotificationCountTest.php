<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\User\Notification;

use App\DB\Entity\User\Notifications\CatroNotification;
use App\DB\Entity\User\Notifications\StudioCommentNotification;
use App\DB\EntityRepository\User\Notification\NotificationRepository;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(NotificationRepository::class)]
final class StudioCommentNotificationCountTest extends KernelTestCase
{
  public function testStudioCommentIsListedAndCountedAsCommentAndStudio(): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $repository = self::getContainer()->get(NotificationRepository::class);
    $this->assertInstanceOf(NotificationRepository::class, $repository);
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $user = $users->insertUser(['name' => 'studiomember'.uniqid()]);

    $notification = new StudioCommentNotification($user, null, null);
    $em->persist($notification);
    $em->persist(new CatroNotification($user, 'unrelated', 'unrelated'));
    $em->flush();

    foreach (['comment', 'studio'] as $type) {
      $listed = $repository->getNotificationsPageData($user, $type, 20, null, null)['notifications'];
      $this->assertSame([$notification->getId()], array_map(static fn (CatroNotification $n): ?string => $n->getId(), $listed), $type);
    }

    $counts = $repository->getUnseenCounts($user);
    $this->assertSame(2, $counts['total']);
    $this->assertSame(1, $counts['studio']);
    $this->assertSame(1, $counts['comment']);
  }
}
