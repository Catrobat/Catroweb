<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User\Notification;

use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\Notifications\CatroNotification;
use App\DB\Entity\User\Notifications\CommentNotification;
use App\DB\Entity\User\Notifications\DocCommentNotification;
use App\DB\Entity\User\Notifications\StudioCommentNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\Notification\NotificationRepository;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\Notification\NotificationManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[CoversClass(NotificationManager::class)]
final class NotificationManagerTest extends KernelTestCase
{
  public function testRemoveCommentNotificationsKeepsThoseOfOtherComments(): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $repository = self::getContainer()->get(NotificationRepository::class);
    $this->assertInstanceOf(NotificationRepository::class, $repository);

    $owner = $users->insertUser(['name' => 'owner'.uniqid()]);
    $maintainer = $users->insertUser(['name' => 'maintainer'.uniqid()]);
    $deleted = $this->createComment($em, $owner);
    $kept = $this->createComment($em, $owner);

    $kept_comment_notification = new CommentNotification($owner, $kept);
    $kept_doc_notification = new DocCommentNotification($maintainer, $kept);
    $member = $users->insertUser(['name' => 'member'.uniqid()]);
    $kept_studio_notification = new StudioCommentNotification($member, null, $owner, $kept);
    $manager = new NotificationManager($em, $this->createStub(MessageBusInterface::class));
    $manager->addNotifications([
      new CommentNotification($owner, $deleted),
      new DocCommentNotification($owner, $deleted),
      new DocCommentNotification($maintainer, $deleted),
      new StudioCommentNotification($member, null, $owner, $deleted),
      $kept_comment_notification,
      $kept_doc_notification,
      $kept_studio_notification,
    ]);

    $manager->removeCommentNotifications($deleted);

    $this->assertSame([$kept_comment_notification->getId()], $this->notificationIds($repository, $owner));
    $this->assertSame([$kept_doc_notification->getId()], $this->notificationIds($repository, $maintainer));
    $this->assertSame([$kept_studio_notification->getId()], $this->notificationIds($repository, $member));
  }

  private function createComment(EntityManagerInterface $em, User $user): UserComment
  {
    $comment = new UserComment()
      ->setUser($user)
      ->setUsername($user->getUserIdentifier())
      ->setText('a comment')
      ->setUploadDate(new \DateTime())
    ;
    $em->persist($comment);
    $em->flush();

    return $comment;
  }

  /**
   * @return array<string|null>
   */
  private function notificationIds(NotificationRepository $repository, User $user): array
  {
    return array_map(
      static fn (CatroNotification $notification): ?string => $notification->getId(),
      $repository->getNotificationsPageData($user, 'comment', 20, null, null)['notifications'],
    );
  }
}
