<?php

declare(strict_types=1);

namespace App\User\Notification;

use App\DB\Entity\Project\Project;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\Notifications\CommentNotification;
use App\DB\Entity\User\Notifications\DocCommentNotification;
use App\DB\Entity\User\Notifications\StudioCommentNotification;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

class NotificationManager
{
  public function __construct(private readonly EntityManagerInterface $em, private readonly MessageBusInterface $message_bus)
  {
  }

  /** A popular uploader has thousands of followers: their notifications are written on the default worker. */
  public function queueNewProjectNotifications(Project $project): void
  {
    $this->message_bus->dispatch(new NotifyFollowersOfNewProject((string) $project->getId()));
  }

  public function addNotification(mixed $notification, bool $flush = true): void
  {
    $this->em->persist($notification);
    if ($flush) {
      $this->em->flush();
    }
  }

  public function addNotifications(mixed $notifications): void
  {
    foreach ($notifications as $notification) {
      $this->em->persist($notification);
    }

    $this->em->flush();
  }

  public function removeNotification(mixed $notification): void
  {
    $this->em->remove($notification);
    $this->em->flush();
  }

  /** Deleting a comment only marks its row as deleted, so no cascade removes the notifications about it. */
  public function removeCommentNotifications(UserComment $comment): void
  {
    foreach ([CommentNotification::class, DocCommentNotification::class, StudioCommentNotification::class] as $notification_class) {
      $this->em->createQueryBuilder()
        ->delete($notification_class, 'n')
        ->where('n.comment = :comment')
        ->setParameter('comment', $comment)
        ->getQuery()
        ->execute()
      ;
    }
  }

  public function markSeen(mixed $notifications): void
  {
    foreach ($notifications as $notification) {
      $notification->setSeen(true);
      $this->em->persist($notification);
    }

    $this->em->flush();
  }
}
