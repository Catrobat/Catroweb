<?php

declare(strict_types=1);

namespace App\Project;

use App\DB\Entity\Flavor;
use App\DB\Entity\User\User;
use Symfony\Component\HttpFoundation\File\File;

class AddProjectRequest
{
  public function __construct(private User $user, private File $project_file, private readonly ?string $ip = '127.0.0.1', private ?string $language = null, private readonly ?string $flavor = Flavor::POCKETCODE, private readonly ?string $project_id = null, private readonly ?int $scratch_id = null, private readonly bool $restore = false, private readonly bool $private = false, private readonly bool $preserve_flavor = false)
  {
  }

  public function getUser(): User
  {
    return $this->user;
  }

  public function setUser(User $user): void
  {
    $this->user = $user;
  }

  public function getProjectFile(): File
  {
    return $this->project_file;
  }

  public function setProjectFile(File $project_file): void
  {
    $this->project_file = $project_file;
  }

  public function getIp(): ?string
  {
    return $this->ip;
  }

  public function getLanguage(): ?string
  {
    return $this->language;
  }

  public function setLanguage(?string $language): void
  {
    $this->language = $language;
  }

  public function getFlavor(): ?string
  {
    return $this->flavor;
  }

  public function getProjectId(): ?string
  {
    return $this->project_id;
  }

  /** A restore of lost files: keeps the upload date, tells no followers and skips the version check. */
  public function isRestore(): bool
  {
    return $this->restore;
  }

  /** Uploads the project as private. Without it, an update keeps the visibility its owner chose. */
  public function isPrivate(): bool
  {
    return $this->private;
  }

  /** Resumable uploads use the flavor saved at session creation. */
  public function shouldPreserveFlavor(): bool
  {
    return $this->preserve_flavor;
  }

  /** Set on projects converted from Scratch, so the first persisted row already says where it came from. */
  public function getScratchId(): ?int
  {
    return $this->scratch_id;
  }
}
