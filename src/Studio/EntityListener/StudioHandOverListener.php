<?php

declare(strict_types=1);

namespace App\Studio\EntityListener;

use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Studios\StudioUserRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hands a studio over to its longest-standing member when the account of its last admin is deleted, because nobody can
 * join, moderate or delete a studio without an admin.
 */
#[AsEntityListener(event: Events::preRemove, method: 'preRemove', entity: User::class)]
class StudioHandOverListener
{
  public function __construct(
    // Lazy, because Doctrine builds this listener together with the entity manager the repository needs.
    #[Autowire(lazy: true)]
    private readonly StudioUserRepository $studio_user_repository,
  ) {
  }

  public function preRemove(User $user, PreRemoveEventArgs $args): void
  {
    $leaving = [(string) $user->getId()];
    // Several accounts can go in one flush. The database still has those that were removed before this one.
    foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityDeletions() as $entity) {
      if ($entity instanceof User) {
        $leaving[] = (string) $entity->getId();
      }
    }

    foreach ($this->studio_user_repository->findStudiosLosingTheirLastAdmin($leaving) as $studio) {
      $this->studio_user_repository->findLongestMember($studio, $leaving)
        ?->setRole(StudioUser::ROLE_ADMIN)
        ->setUpdatedOn(new \DateTime())
      ;
    }
  }
}
