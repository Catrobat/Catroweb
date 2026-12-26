<?php

declare(strict_types=1);

namespace App\MediaLibrary\EntityListener;

use App\DB\Entity\MediaLibrary\MediaAsset;
use App\DB\EntityRepository\MediaLibrary\MediaAssetRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Deletes the file and the thumbnails of a media asset that is removed, whichever way it is removed (API, admin, batch
 * delete). Doctrine resets the id once the row is gone, so it is noted before, and the files go after the flush has
 * committed: a failed flush must not leave an asset without its file.
 *
 * A file that cannot be deleted is logged and stays: it must neither break the request nor undo the deletion.
 */
#[AsEntityListener(event: Events::preRemove, method: 'preRemove', entity: MediaAsset::class)]
#[AsEntityListener(event: Events::postRemove, method: 'postRemove', entity: MediaAsset::class)]
#[AsDoctrineListener(event: Events::postFlush)]
class MediaAssetFileRemovalListener implements ResetInterface
{
  /** @var array<string, string> asset id => extension */
  private array $pending_files = [];

  public function __construct(
    // Lazy, because Doctrine builds this listener together with the entity manager the repository needs.
    #[Autowire(lazy: true)]
    private readonly MediaAssetRepository $asset_repository,
    private readonly LoggerInterface $logger,
  ) {
  }

  public function preRemove(MediaAsset $asset, PreRemoveEventArgs $args): void
  {
    $asset->setRemovedId($asset->getId());
  }

  public function postRemove(MediaAsset $asset, PostRemoveEventArgs $args): void
  {
    $id = $asset->getRemovedId();
    if (null !== $id) {
      $this->pending_files[$id] = $asset->getExtension();
    }
  }

  public function postFlush(PostFlushEventArgs $args): void
  {
    $files = $this->pending_files;
    $this->pending_files = [];
    if ([] === $files) {
      return;
    }

    try {
      // A flush that failed after the removal was noted leaves its files behind: never delete one an asset still has.
      $still_used = $args->getObjectManager()->createQueryBuilder()
        ->select('a.id')
        ->from(MediaAsset::class, 'a')
        ->where('a.id IN (:ids)')
        ->setParameter('ids', array_keys($files))
        ->getQuery()
        ->getSingleColumnResult()
      ;
    } catch (\Throwable $e) {
      $this->logger->error('Checking the files of removed media assets failed: '.$e->getMessage(), ['exception' => $e]);

      return;
    }

    foreach (array_diff_key($files, array_flip(array_map(strval(...), $still_used))) as $id => $extension) {
      try {
        $this->asset_repository->removeFile((string) $id, $extension);
      } catch (\Throwable $e) {
        $this->logger->error('Deleting the files of the removed media asset "'.$id.'" failed: '.$e->getMessage(), ['exception' => $e]);
      }
    }
  }

  #[\Override]
  public function reset(): void
  {
    $this->pending_files = [];
  }
}
