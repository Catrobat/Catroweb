<?php

declare(strict_types=1);

namespace App\User\EntityListener;

use App\DB\Entity\User\User;
use App\DB\EntityRepository\User\ResetPasswordRequestRepository;
use App\Security\Authentication\PasswordSessionService;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * Refresh tokens are stored by username: one that outlives its account or its name opens the next account with that name.
 * Restore keys of a deleted account go with it (ON DELETE CASCADE).
 *
 * postUpdate runs before UserPostUpdateEntityListener, which flushes again and thereby empties the change set.
 */
#[AsEntityListener(event: Events::postUpdate, method: 'postUpdate', entity: User::class, priority: 10)]
#[AsEntityListener(event: Events::postRemove, method: 'postRemove', entity: User::class)]
readonly class UserSessionEntityListeners
{
  public function __construct(
    private PasswordSessionService $password_sessions,
    private ResetPasswordRequestRepository $reset_password_requests,
  ) {
  }

  public function postUpdate(User $user, PostUpdateEventArgs $args): void
  {
    $changes = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($user);
    if (isset($changes['username'])) {
      $this->password_sessions->revokeAll((string) $changes['username'][0]);
    }

    if (isset($changes['username']) || isset($changes['credentials_changed_at'])) {
      $this->password_sessions->revokeAll($user->getUserIdentifier());
    }

    // A password change or a suspension; restore keys belong to the account, not the name, so a rename keeps them.
    if (isset($changes['credentials_changed_at'])) {
      $this->password_sessions->revokeRestoreCredentials($user);
    }

    // A reset link belongs to the password and the address it was requested for.
    if (isset($changes['password']) || isset($changes['emailCanonical'])) {
      $this->reset_password_requests->removeRequests($user);
    }
  }

  public function postRemove(User $user, PostRemoveEventArgs $args): void
  {
    $this->password_sessions->revokeAll($user->getUserIdentifier());
  }
}
