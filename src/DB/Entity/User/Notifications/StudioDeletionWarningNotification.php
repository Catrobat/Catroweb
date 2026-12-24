<?php

declare(strict_types=1);

namespace App\DB\Entity\User\Notifications;

use App\DB\Entity\Studio\Studio;
use App\DB\Entity\User\User;
use Doctrine\ORM\Mapping as ORM;

/**
 * Tells a studio admin, or someone waiting on a join request, that the empty, inactive studio will be deleted. The
 * studio name is kept in the inherited message column, so the notice still reads right after the studio is gone.
 */
#[ORM\Entity]
class StudioDeletionWarningNotification extends CatroNotification
{
  public const int DAYS_UNTIL_DELETION = 30;

  private const string TYPE_REQUESTER = 'studio_deletion_warning_requester';

  public function __construct(
    User $user,
    // Not the studio_id of the other studio notifications: those are deleted with the studio.
    #[ORM\JoinColumn(name: 'warned_studio_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[ORM\ManyToOne(targetEntity: Studio::class)]
    private ?Studio $studio = null,
    bool $for_requester = false,
  ) {
    parent::__construct($user, '', $studio?->getName() ?? '', $for_requester ? self::TYPE_REQUESTER : 'studio_deletion_warning');
  }

  public function isForRequester(): bool
  {
    return self::TYPE_REQUESTER === $this->getType();
  }

  public function getStudio(): ?Studio
  {
    return $this->studio;
  }

  public function getStudioName(): string
  {
    return $this->getMessage();
  }
}
