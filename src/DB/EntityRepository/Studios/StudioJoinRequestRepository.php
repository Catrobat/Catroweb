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

  /**
   * @param string[] $studio_ids
   *
   * @return array<string, int>
   */
  public function countPendingJoinRequestsBatch(array $studio_ids): array
  {
    if ([] === $studio_ids) {
      return [];
    }

    $rows = $this->createQueryBuilder('request')
      ->select('IDENTITY(request.studio) AS studio_id, COUNT(request.id) AS total')
      ->where('request.studio IN (:ids)')
      ->andWhere('request.status = :status')
      ->setParameter('ids', $studio_ids)
      ->setParameter('status', StudioJoinRequest::STATUS_PENDING)
      ->groupBy('request.studio')
      ->getQuery()
      ->getArrayResult()
    ;

    $counts = [];
    foreach ($rows as $row) {
      $counts[$row['studio_id']] = (int) $row['total'];
    }

    return $counts;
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
}
