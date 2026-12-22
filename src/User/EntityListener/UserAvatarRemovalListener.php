<?php

declare(strict_types=1);

namespace App\User\EntityListener;

use App\DB\Entity\User\User;
use App\User\UserAvatarService;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Deletes the avatar files of a user that is removed, whichever way it is removed (API, admin, cleanup commands,
 * parental consent, cascades). The row no longer says which files were the user's afterwards, so the key is noted
 * while the entity is removed and the files go after the flush has committed.
 *
 * A file that cannot be deleted is logged and stays: it must neither break the request nor undo the deletion.
 * `catrobat:clean:orphaned-avatars` sweeps what is left.
 */
#[AsEntityListener(event: Events::postRemove, method: 'postRemove', entity: User::class)]
#[AsDoctrineListener(event: Events::postFlush)]
class UserAvatarRemovalListener implements ResetInterface
{
  /** @var list<string> */
  private array $pending_keys = [];

  public function __construct(
    private readonly UserAvatarService $user_avatar_service,
    private readonly EntityManagerInterface $entity_manager,
    private readonly LoggerInterface $logger,
  ) {
  }

  public function postRemove(User $user, PostRemoveEventArgs $args): void
  {
    $key = $user->getAvatarKey();
    if (null !== $key && '' !== $key) {
      $this->pending_keys[] = $key;
    }
  }

  public function postFlush(): void
  {
    $keys = $this->pending_keys;
    $this->pending_keys = [];
    if ([] === $keys) {
      return;
    }

    try {
      // A flush that failed after the removal was noted leaves its keys behind: never delete one a user still has.
      $still_used = $this->entity_manager->createQueryBuilder()
        ->select('u.avatar_key')
        ->from(User::class, 'u')
        ->where('u.avatar_key IN (:keys)')
        ->setParameter('keys', $keys)
        ->getQuery()
        ->getSingleColumnResult()
      ;
    } catch (\Throwable $e) {
      $this->logger->error('Checking the avatar files of removed users failed: '.$e->getMessage(), ['exception' => $e]);

      return;
    }

    foreach (array_diff($keys, array_map(strval(...), $still_used)) as $key) {
      try {
        $this->user_avatar_service->removeFiles($key);
      } catch (\Throwable $e) {
        $this->logger->error('Deleting the avatar files "'.$key.'" of a removed user failed: '.$e->getMessage(), ['exception' => $e]);
      }
    }
  }

  #[\Override]
  public function reset(): void
  {
    $this->pending_keys = [];
  }
}
