<?php

declare(strict_types=1);

namespace App\Project\EntityListener;

use App\DB\Entity\Project\Project;
use App\DB\EntityRepository\Project\ProjectRepository;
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
 * Files can't be rolled back, so they are only touched after the flush. A failed flush changes nothing. By then another
 * request may have hidden or restored the project as well, so the database is asked again. Changes made with raw SQL don't
 * come by here, catrobat:sync:hidden-project-images finds them once a day.
 */
#[AsEntityListener(event: Events::postUpdate, method: 'postUpdate', entity: Project::class)]
#[AsEntityListener(event: Events::preRemove, method: 'preRemove', entity: Project::class)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
class HiddenProjectImagesListener implements ResetInterface
{
  /** @var array<string, 'sync'|'delete'> what to do with the images, by project id */
  private array $pending = [];

  public function __construct(
    // Lazy, because Doctrine builds this listener at the first flush of any kind.
    #[Autowire(lazy: true)]
    private readonly ScreenshotRepository $screenshot_repository,
    #[Autowire(lazy: true)]
    private readonly ProjectRepository $project_repository,
    private readonly LoggerInterface $logger,
  ) {
  }

  public function postUpdate(Project $project, PostUpdateEventArgs $args): void
  {
    $changes = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($project);
    if (isset($changes['visible']) || isset($changes['auto_hidden'])) {
      $this->pending[(string) $project->getId()] = 'sync';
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
      if ('sync' === $action) {
        $this->attempt($action, $project_id, fn (): bool => $this->screenshot_repository->sync(
          $project_id,
          fn (): bool => $this->project_repository->isHidden($project_id),
        ));
      } else {
        // On their own, because nothing comes back for the images of a removed project if the first one fails.
        $this->attempt($action, $project_id, fn () => $this->screenshot_repository->deleteScreenshot($project_id));
        $this->attempt($action, $project_id, fn () => $this->screenshot_repository->deleteThumbnail($project_id));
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

  /** The change in the database stands, so a failure must not break the request. */
  private function attempt(string $action, string $project_id, callable $change): void
  {
    try {
      $change();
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
