<?php

declare(strict_types=1);

namespace App\User;

/** Re-indexes the projects of a user for search, e.g. after a rename: every project document carries its owner's username. */
final readonly class ReindexUserProjects
{
  public function __construct(public string $user_id)
  {
  }
}
