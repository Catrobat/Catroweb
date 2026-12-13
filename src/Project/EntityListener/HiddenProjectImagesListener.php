<?php

declare(strict_types=1);

namespace App\Project\EntityListener;

use App\DB\Entity\Project\Project;
use App\Storage\ScreenshotRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Takes a project's images off the web when it is hidden or deleted (deleting only clears `visible`), and puts them back
 * when it is restored. When the project itself goes, for example with its owner's account, its images are deleted.
 *
 * Files can't be rolled back, so they are only touched after the flush. A failed flush changes nothing. Changes made with
 * raw SQL don't come by here, catrobat:sync:hidden-project-images finds them once a day.
 */
#[AsEntityListener(event: Events::postUpdate, method: 'postUpdate', entity: Project::class)]
#[AsEntityListener(event: Events::preRemove, method: 'preRemove', entity: Project::class)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
class HiddenProjectImagesListener implements ResetInterface
{
  /** @var array<string, 'hide'|'show'|'delete'> what to do with the images, by project id */
  private array $pending = [];

  public function __construct(
    // Lazy, because Doctrine builds this listener at the first flush of any kind.
    #[Autowire(lazy: true)]
    private readonly ScreenshotRepository $screenshot_repository,
    private readonly LoggerInterface $logger,
  ) {
  }

  public function postUpdate(Project $project, PostUpdateEventArgs $args): void
  {
    $changes = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($project);
    if (isset($changes['visible']) || isset($changes['auto_hidden'])) {
      $this->pending[(string) $project->getId()] = !$project->isVisible() || $project->getAutoHidden() ? 'hide' : 'show';
    }
  }

  /** Before the flush, because Doctrine takes the id off a removed entity. */
  public function preRemove(Project $project): void
  {
    $this->pending[(string) $project->getId()] = 'delete';
  }

  public function postFlush(): void
  {
    $pending = $this->pending;
    $this->pending = [];
    foreach ($pending as $project_id => $action) {
      // A numeric id (test fixtures) becomes an int array key
      $project_id = (string) $project_id;
      try {
        if ('hide' === $action) {
          $this->screenshot_repository->hide($project_id);
        } elseif ('show' === $action) {
          $this->screenshot_repository->show($project_id);
        } else {
          $this->screenshot_repository->deleteScreenshot($project_id);
          $this->screenshot_repository->deleteThumbnail($project_id);
        }
      } catch (\Throwable $e) {
        $this->logger->error('Could not {action} the images of project {id}: {error}', [
          'action' => $action,
          'id' => $project_id,
          'error' => $e->getMessage(),
          'exception' => $e,
        ]);
      }
    }
  }

  /** A failed flush closes the entity manager, which clears it. */
  public function onClear(): void
  {
    $this->pending = [];
  }

  #[\Override]
  public function reset(): void
  {
    $this->pending = [];
  }
}
