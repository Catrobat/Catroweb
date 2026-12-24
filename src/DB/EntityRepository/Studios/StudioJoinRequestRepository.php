<?php

declare(strict_types=1);

namespace App\DB\EntityRepository\Studios;

use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioJoinRequest;
use App\DB\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<StudioJoinRequest>
 */
class StudioJoinRequestRepository extends ServiceEntityRepository
{
  public function __construct(ManagerRegistry $managerRegistry)
  {
    parent::__construct($managerRegistry, StudioJoinRequest::class);
  }

  public function findPendingJoinRequests(Studio $studio): array
  {
    return $this->findBy(['studio' => $studio, 'status' => StudioJoinRequest::STATUS_PENDING]);
  }

  public function findApprovedJoinRequests(Studio $studio): array
  {
    return $this->findBy(['studio' => $studio, 'status' => StudioJoinRequest::STATUS_APPROVED]);
  }

  public function findDeclinedJoinRequests(Studio $studio): array
  {
    return $this->findBy(['studio' => $studio, 'status' => StudioJoinRequest::STATUS_DECLINED]);
  }

  public function findJoinRequestById(string $joinRequestId): ?StudioJoinRequest
  {
    return $this->findOneBy(['id' => $joinRequestId]);
  }

  public function findJoinRequestByUserAndStudio(User $user, Studio $studio): ?StudioJoinRequest
  {
    return $this->findOneBy(['user' => $user, 'studio' => $studio]);
  }

  public function deleteJoinRequestById(string $joinRequestId): void
  {
    $joinRequest = $this->findJoinRequestById($joinRequestId);

    if ($joinRequest instanceof StudioJoinRequest) {
      $entityManager = $this->getEntityManager();
      $entityManager->remove($joinRequest);
      $entityManager->flush();
    }
  }

  /**
   * @param string[] $studioIds
   *
   * @return array<string, string> studio ID => status of the user's join request
   */
  public function findJoinRequestStatusesBatch(User $user, array $studioIds): array
  {
    if ([] === $studioIds) {
      return [];
    }

    $rows = $this->createQueryBuilder('jr')
      ->select('IDENTITY(jr.studio) AS studio_id, jr.status AS status')
      ->where('jr.user = :user')
      ->andWhere('jr.studio IN (:ids)')
      ->setParameter('user', $user)
      ->setParameter('ids', $studioIds)
      ->getQuery()
      ->getArrayResult()
    ;

    $map = [];
    foreach ($rows as $row) {
      $map[$row['studio_id']] = $row['status'];
    }

    return $map;
  }

  /**
   * @param string[] $studioIds
   *
   * @return array<string, int> studio ID => number of pending join requests
   */
  public function countPendingJoinRequestsBatch(array $studioIds): array
  {
    if ([] === $studioIds) {
      return [];
    }

    $rows = $this->createQueryBuilder('jr')
      ->select('IDENTITY(jr.studio) AS studio_id, COUNT(jr.id) AS cnt')
      ->where('jr.studio IN (:ids)')
      ->andWhere('jr.status = :status')
      ->setParameter('ids', $studioIds)
      ->setParameter('status', StudioJoinRequest::STATUS_PENDING)
      ->groupBy('jr.studio')
      ->getQuery()
      ->getArrayResult()
    ;

    $map = [];
    foreach ($rows as $row) {
      $map[$row['studio_id']] = (int) $row['cnt'];
    }

    return $map;
  }
}
