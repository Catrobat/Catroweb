<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\User\Notification;

use App\DB\Entity\User\Notifications\CatroNotification;
use App\DB\Entity\User\Notifications\DocCommentNotification;
use App\DB\EntityRepository\User\Notification\NotificationRepository;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(NotificationRepository::class)]
final class DocCommentNotificationCountTest extends KernelTestCase
{
  public function testDocCommentIsListedAndCountedAsComment(): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $repository = self::getContainer()->get(NotificationRepository::class);
    $this->assertInstanceOf(NotificationRepository::class, $repository);
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $user = $users->insertUser(['name' => 'maintainer'.uniqid()]);

    $notification = new DocCommentNotification($user, null);
    $em->persist($notification);
    $em->persist(new CatroNotification($user, 'unrelated', 'unrelated'));
    $em->flush();

    $listed = $repository->getNotificationsPageData($user, 'comment', 20, null, null)['notifications'];
    $this->assertSame([$notification->getId()], array_map(static fn (CatroNotification $n): ?string => $n->getId(), $listed));

    $counts = $repository->getUnseenCounts($user);
    $this->assertSame(2, $counts['total']);
    $this->assertSame(1, $counts['comment']);
  }
}
