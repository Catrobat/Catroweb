<?php

declare(strict_types=1);

namespace App\Project\Event;

use App\DB\Entity\Project\Project;
use Symfony\Contracts\EventDispatcher\Event;

class ProjectFilesStoredEvent extends Event
{
  public function __construct(private readonly Project $project)
  {
  }

  public function getProjectEntity(): Project
  {
    return $this->project;
  }
}
