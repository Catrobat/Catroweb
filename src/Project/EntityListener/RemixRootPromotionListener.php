<?php

declare(strict_types=1);

namespace App\Project\EntityListener;

use App\DB\Entity\Project\Project;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Promotes orphaned remix descendants to remix roots when their ancestor project is deleted
 * (whether via StorageLifecycleService::hardDeleteProject() or cascade deletion of a user account).
 */
#[AsEntityListener(event: Events::preRemove, method: 'preRemove', entity: Project::class)]
#[AsEntityListener(event: Events::postRemove, method: 'postRemove', entity: Project::class)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
class RemixRootPromotionListener implements ResetInterface
{
  /** @var list<string> */
  private array $pending_descendants = [];

  public function preRemove(Project $project, PreRemoveEventArgs $args): void
  {
    $project_id = $project->getId();
    if (null === $project_id || '' === $project_id) {
      return;
    }

    /** @var list<string> $descendants */
    $descendants = $args->getObjectManager()->getConnection()->fetchFirstColumn(
      'SELECT DISTINCT descendant_id FROM program_remix_relation WHERE ancestor_id = ? AND depth > 0',
      [$project_id],
    );

    if ([] !== $descendants) {
      $this->pending_descendants = array_values(array_unique([...$this->pending_descendants, ...$descendants]));
    }
  }

  public function postRemove(Project $project, PostRemoveEventArgs $args): void
  {
    if ([] === $this->pending_descendants) {
      return;
    }

    $placeholders = implode(', ', array_fill(0, count($this->pending_descendants), '?'));
    $args->getObjectManager()->getConnection()->executeStatement(
      'UPDATE program SET remix_root = 1 WHERE id IN ('.$placeholders.') AND NOT EXISTS (SELECT 1 FROM program_remix_relation r WHERE r.descendant_id = program.id AND r.depth > 0)',
      $this->pending_descendants,
    );
    $this->pending_descendants = [];
  }

  public function postFlush(): void
  {
    $this->pending_descendants = [];
  }

  public function onClear(): void
  {
    $this->pending_descendants = [];
  }

  #[\Override]
  public function reset(): void
  {
    $this->pending_descendants = [];
  }
}
