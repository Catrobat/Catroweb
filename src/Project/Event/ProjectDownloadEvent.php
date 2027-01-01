<?php

declare(strict_types=1);

namespace App\Project\Event;

use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use Symfony\Contracts\EventDispatcher\Event;

class ProjectDownloadEvent extends Event
{
  public function __construct(protected ?User $user, protected Project $project)
  {
  }

  public function getUser(): ?User
  {
    return $this->user;
  }

  public function getProject(): Project
  {
    return $this->project;
  }
}
