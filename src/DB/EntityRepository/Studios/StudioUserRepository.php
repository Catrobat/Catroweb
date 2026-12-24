<?php

declare(strict_types=1);

namespace App\DB\EntityRepository\Studios;

use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\User;
use App\User\UserManager;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends ServiceEntityRepository<StudioUser>
 */
class StudioUserRepository extends ServiceEntityRepository
{
  public function __construct(ManagerRegistry $managerRegistry)
  {
    parent::__construct($managerRegistry, StudioUser::class);
  }

  public function findAllStudioUsers(?Studio $studio, ?int $limit = null, int $offset = 0): array
  {
    return $this->findBy(['studio' => $studio, 'status' => StudioUser::STATUS_ACTIVE], null, $limit, $offset);
  }

  public function findStudioAdmin(?Studio $studio): ?StudioUser
  {
    return $this->findOneBy(['studio' => $studio, 'role' => StudioUser::ROLE_ADMIN, 'status' => StudioUser::STATUS_ACTIVE]);
  }

  public function findStudioUser(?UserInterface $user, Studio $studio): ?StudioUser
  {
    return $this->findOneBy(['studio' => $studio, 'user' => $user]);
  }

  public function countStudioUsers(?Studio $studio): int
  {
    return $this->count(['studio' => $studio, 'status' => 'active']);
  }

  /**
   * The active member who has been in the studio the longest and can use their account; not an admin.
   *
   * @param string[] $leaving_user_ids accounts that are being deleted
   */
  public function findLongestMember(Studio $studio, array $leaving_user_ids): ?StudioUser
  {
    return $this->createQueryBuilder('su')
      ->join('su.user', 'u')
      ->where('su.studio = :studio')
      ->andWhere('su.role = :role')
      ->andWhere('su.status = :status')
      ->andWhere('u.enabled = true')
      ->andWhere('u.profile_hidden = false')
      ->andWhere('u.consent_status NOT IN (:blocked_consent)')
      ->andWhere('u.id NOT IN (:leaving)')
      ->setParameter('studio', $studio)
      ->setParameter('role', StudioUser::ROLE_MEMBER)
      ->setParameter('status', StudioUser::STATUS_ACTIVE)
      ->setParameter('blocked_consent', UserManager::BLOCKED_CONSENT)
      ->setParameter('leaving', $leaving_user_ids)
      ->orderBy('su.created_on', \SortDirection::Ascending)
      ->addOrderBy('su.id', \SortDirection::Ascending)
      ->setMaxResults(1)
      ->getQuery()
      ->getOneOrNullResult()
    ;
  }

  /**
   * @param string[] $leaving_user_ids accounts that are being deleted
   *
   * @return Studio[] those with an admin among these accounts, and no other one
   */
  public function findStudiosLosingTheirLastAdmin(array $leaving_user_ids): array
  {
    $admins = 'SELECT 1 FROM '.StudioUser::class.' %1$s WHERE %1$s.studio = s AND %1$s.role = :role AND %1$s.status = :status';

    return $this->getEntityManager()->createQueryBuilder()
      ->select('s')
      ->from(Studio::class, 's')
      ->where('EXISTS ('.sprintf($admins, 'leaving').' AND leaving.user IN (:leaving))')
      ->andWhere('NOT EXISTS ('.sprintf($admins, 'staying').' AND staying.user NOT IN (:leaving))')
      ->setParameter('role', StudioUser::ROLE_ADMIN)
      ->setParameter('status', StudioUser::STATUS_ACTIVE)
      ->setParameter('leaving', $leaving_user_ids)
      ->getQuery()
      ->getResult()
    ;
  }

  public function countStudioAdmins(Studio $studio): int
  {
    return $this->count(['studio' => $studio, 'role' => StudioUser::ROLE_ADMIN, 'status' => StudioUser::STATUS_ACTIVE]);
  }

  /**
   * @param string[] $studioIds
   *
   * @return array<string, int> studio ID => count
   */
  public function countStudioUsersBatch(array $studioIds): array
  {
    if ([] === $studioIds) {
      return [];
    }

    $qb = $this->getEntityManager()->createQueryBuilder();
    $rows = $qb->select('IDENTITY(su.studio) AS studio_id, COUNT(su.id) AS cnt')
      ->from(StudioUser::class, 'su')
      ->where('su.studio IN (:ids)')
      ->andWhere('su.status = :status')
      ->setParameter('ids', $studioIds)
      ->setParameter('status', 'active')
      ->groupBy('su.studio')
      ->getQuery()
      ->getArrayResult()
    ;

    $map = [];
    foreach ($rows as $row) {
      $map[$row['studio_id']] = (int) $row['cnt'];
    }

    return $map;
  }

  /**
   * @param string[] $studioIds
   *
   * @return array<string, array{role: string, status: string}> studio ID => the user's membership
   */
  public function findMembershipsBatch(User $user, array $studioIds): array
  {
    if ([] === $studioIds) {
      return [];
    }

    $rows = $this->getEntityManager()->createQueryBuilder()
      ->select('IDENTITY(su.studio) AS studio_id, su.role AS role, su.status AS status')
      ->from(StudioUser::class, 'su')
      ->where('su.user = :user')
      ->andWhere('su.studio IN (:ids)')
      ->setParameter('user', $user)
      ->setParameter('ids', $studioIds)
      ->getQuery()
      ->getArrayResult()
    ;

    $map = [];
    foreach ($rows as $row) {
      $map[$row['studio_id']] = ['role' => $row['role'], 'status' => $row['status']];
    }

    return $map;
  }
}
