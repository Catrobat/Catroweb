<?php

declare(strict_types=1);

namespace App\Studio\EntityListener;

use App\DB\Entity\Studio\Studio;
use App\Studio\StudioManager;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Deletes the cover images of a studio that is removed, whichever way it is removed (API, admin, batch delete). The
 * files go after the flush has committed: a failed flush must not leave a studio without its cover.
 *
 * A file that cannot be deleted is logged and stays: it must neither break the request nor undo the deletion.
 */
#[AsEntityListener(event: Events::postRemove, method: 'postRemove', entity: Studio::class)]
#[AsDoctrineListener(event: Events::postFlush)]
class StudioCoverRemovalListener implements ResetInterface
{
  /** @var list<string> */
  private array $pending_keys = [];

  public function __construct(
    // Lazy, because Doctrine builds this listener together with the entity manager the studio manager needs.
    #[Autowire(lazy: true)]
    private readonly StudioManager $studio_manager,
    private readonly LoggerInterface $logger,
  ) {
  }

  public function postRemove(Studio $studio, PostRemoveEventArgs $args): void
  {
    $key = $studio->getCoverAssetPath();
    if (null !== $key && '' !== $key) {
      $this->pending_keys[] = $key;
    }
  }

  public function postFlush(PostFlushEventArgs $args): void
  {
    $keys = $this->pending_keys;
    $this->pending_keys = [];
    if ([] === $keys) {
      return;
    }

    try {
      // A flush that failed after the removal was noted leaves its keys behind: never delete one a studio still has.
      $still_used = $args->getObjectManager()->createQueryBuilder()
        ->select('s.cover_path')
        ->from(Studio::class, 's')
        ->where('s.cover_path IN (:keys)')
        ->setParameter('keys', $keys)
        ->getQuery()
        ->getSingleColumnResult()
      ;
    } catch (\Throwable $e) {
      $this->logger->error('Checking the covers of removed studios failed: '.$e->getMessage(), ['exception' => $e]);

      return;
    }

    foreach (array_diff($keys, array_map(strval(...), $still_used)) as $key) {
      try {
        $this->studio_manager->deleteCoverImage($key);
      } catch (\Throwable $e) {
        $this->logger->warning('Could not delete the cover {key} of a removed studio: {error}', ['key' => $key, 'error' => $e->getMessage()]);
      }
    }
  }

  #[\Override]
  public function reset(): void
  {
    $this->pending_keys = [];
  }
}
