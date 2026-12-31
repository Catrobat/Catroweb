<?php

declare(strict_types=1);

namespace App\Project\CatrobatFile;

use App\Api\Services\Base\AbstractRequestValidator;
use App\Api\Services\Projects\ProjectsRequestValidator;
use App\Project\Event\ProjectBeforeInsertEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: ProjectBeforeInsertEvent::class, method: 'onProjectBeforeInsert')]
class NameValidatorEventListener
{
  public function onProjectBeforeInsert(ProjectBeforeInsertEvent $event): void
  {
    $this->validate($event->getExtractedFile(), $event->isRestore());
  }

  public function validate(ExtractedCatrobatFile $file, bool $restore = false): void
  {
    // A restore keeps a whitespace name: its archive may have been accepted before those were rejected.
    $name = $restore ? $file->getName() : mb_trim($file->getName());
    if ('' === $name) {
      throw new InvalidCatrobatFileException('errors.name.missing', 509);
    }

    if (AbstractRequestValidator::textLength($file->getName()) > ProjectsRequestValidator::MAX_NAME_LENGTH) {
      throw new InvalidCatrobatFileException('errors.name.toolong', 526);
    }
  }
}
