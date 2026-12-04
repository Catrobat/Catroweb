<?php

declare(strict_types=1);

namespace App\Project\EntityListener;

use App\DB\Entity\Project\Special\FeaturedProject;
use App\Storage\ImageRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\HttpFoundation\File\File;

#[AsEntityListener(event: Events::prePersist, method: 'prePersist', entity: FeaturedProject::class)]
#[AsEntityListener(event: Events::postPersist, method: 'postPersist', entity: FeaturedProject::class)]
#[AsEntityListener(event: Events::preUpdate, method: 'preUpdate', entity: FeaturedProject::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'postUpdate', entity: FeaturedProject::class)]
#[AsEntityListener(event: Events::preRemove, method: 'preRemove', entity: FeaturedProject::class)]
#[AsEntityListener(event: Events::postRemove, method: 'postRemove', entity: FeaturedProject::class)]
readonly class FeaturedProjectImageEntityListeners
{
  public function __construct(private ImageRepository $repository)
  {
  }

  public function prePersist(FeaturedProject $featured_project, PrePersistEventArgs $args): void
  {
    $file = $featured_project->file;
    if (!$file instanceof File) {
      return;
    }

    $featured_project->setImageType($file->guessExtension() ?? '');
  }

  /**
   * @throws \ImagickException
   */
  public function postPersist(FeaturedProject $featured_project, PostPersistEventArgs $args): void
  {
    $file = $featured_project->file;
    $id = $featured_project->getId();
    if (!$file instanceof File || null === $id) {
      return;
    }

    $this->repository->save($file, $id, $featured_project->getImageType(), true);
  }

  public function preUpdate(FeaturedProject $featured_project, PreUpdateEventArgs $args): void
  {
    $file = $featured_project->file;
    if (!$file instanceof File) {
      if (null !== $featured_project->old_image_type) {
        $featured_project->setImageType($featured_project->old_image_type);
      }

      return;
    }

    $featured_project->setImageType($file->guessExtension() ?? '');
  }

  /**
   * @throws \ImagickException
   */
  public function postUpdate(FeaturedProject $featured_project, PostUpdateEventArgs $args): void
  {
    $file = $featured_project->file;
    $id = $featured_project->getId();
    if (!$file instanceof File || null === $id) {
      return;
    }

    $this->repository->save($file, $id, $featured_project->getImageType(), true);
  }

  public function preRemove(FeaturedProject $featured_project, PreRemoveEventArgs $args): void
  {
    $featured_project->removed_id = $featured_project->getId();
  }

  public function postRemove(FeaturedProject $featured_project, PostRemoveEventArgs $args): void
  {
    if (null === $featured_project->removed_id) {
      return;
    }

    $this->repository->remove($featured_project->removed_id, $featured_project->getImageType(), true);
  }
}
