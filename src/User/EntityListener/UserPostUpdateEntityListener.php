<?php

declare(strict_types=1);

namespace App\User\EntityListener;

use App\DB\Entity\User\User;
use App\Security\Authentication\VerifyEmail;
use App\User\Achievements\AchievementManager;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;

#[AsEntityListener(event: Events::postUpdate, method: 'postUpdate', entity: User::class)]
class UserPostUpdateEntityListener
{
  public function __construct(protected AchievementManager $achievement_manager, protected VerifyEmail $verify_email)
  {
  }

  /**
   * @throws \Exception
   */
  public function postUpdate(User $user, PostUpdateEventArgs $args): void
  {
    // Run before achievement unlocks: AchievementManager::unlockAchievement() flushes and empties the change set.
    $this->resetEmailVerificationOnEmailPropertyUpdate($user, $args->getObjectManager());

    $this->achievement_manager->unlockAchievementPerfectProfile($user);
    $this->achievement_manager->unlockAchievementBronzeUser($user);
  }

  protected function resetEmailVerificationOnEmailPropertyUpdate(User $user, EntityManagerInterface $entity_manager): void
  {
    $unit_of_work = $entity_manager->getUnitOfWork();
    $changes = $unit_of_work->getEntityChangeSet($user);

    // A new spelling of the same address is no change (as in UserRequestValidator and UserApiProcessor).
    // An unverified user still gets a new mail: the link is signed with the exact spelling.
    if (isset($changes['email']) && (!$user->isVerified() || mb_strtolower((string) $changes['email'][0]) !== mb_strtolower((string) $changes['email'][1]))) {
      $user->setVerified(false);
      $user->setUnverifiedSince(new \DateTime());
      $entity_manager->persist($user);
      $entity_manager->flush();
      $this->verify_email->init($user)->send();
    }
  }
}
