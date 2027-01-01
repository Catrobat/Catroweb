<?php

declare(strict_types=1);

namespace App\Project\Event;

use App\DB\Entity\Project\Project;
use App\Project\CatrobatFile\ExtractedCatrobatFile;
use Symfony\Contracts\EventDispatcher\Event;

class ProjectBeforePersistEvent extends Event
{
  public function __construct(protected ExtractedCatrobatFile $extracted_file, protected Project $project, public readonly bool $preserve_flavor = false)
  {
  }

  public function getExtractedFile(): ExtractedCatrobatFile
  {
    return $this->extracted_file;
  }

  public function getProjectEntity(): Project
  {
    return $this->project;
  }
}
