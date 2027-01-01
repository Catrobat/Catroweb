<?php

declare(strict_types=1);

namespace App\Project\CodeView;

use App\Project\Event\ProjectFilesStoredEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Exports an uploaded project's code view on the default worker, so neither the upload nor its first viewer waits.
 * If it fails, the first view tries again.
 */
#[AsEventListener(event: ProjectFilesStoredEvent::class, method: 'onProjectFilesStored')]
class CodeViewExportEventListener
{
  public function __construct(
    private readonly CodeViewExportStore $store,
  ) {
  }

  public function onProjectFilesStored(ProjectFilesStoredEvent $event): void
  {
    $this->store->queue($event->getProjectEntity());
  }
}
