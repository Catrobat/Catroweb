<?php

declare(strict_types=1);

namespace App\DB\EntityRepository\Project;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\ProjectLike;
use App\DB\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProjectLike>
 */
class ProjectLikeRepository extends ServiceEntityRepository
{
  public function __construct(ManagerRegistry $managerRegistry)
  {
    parent::__construct($managerRegistry, ProjectLike::class);
  }

  public function likeTypeCount(string $program_id, int $type): int
  {
    $qb = $this->createQueryBuilder('l');

    return (int) $qb
      ->select('COUNT(l)')
      ->where($qb->expr()->eq('l.program_id', ':program_id'))
      ->andWhere($qb->expr()->eq('l.type', ':type'))
      ->setParameter(':program_id', $program_id)
      ->setParameter(':type', $type)
      ->getQuery()
      ->getSingleScalarResult()
    ;
  }

  public function totalLikeCount(string $program_id): int
  {
    $qb = $this->createQueryBuilder('l');

    return (int) $qb
      ->select('COUNT(l)')
      ->where($qb->expr()->eq('l.program_id', ':program_id'))
      ->setParameter(':program_id', $program_id)
      ->getQuery()
      ->getSingleScalarResult()
    ;
  }

  /**
   * Get all reaction counts grouped by type in a single query.
   *
   * @return array<int, int> map of type_id => count
   */
  public function getReactionCountsByType(string $project_id): array
  {
    $qb = $this->createQueryBuilder('l');

    /** @var array<array{type: int, cnt: string}> $results */
    $results = $qb
      ->select('l.type, COUNT(l) AS cnt')
      ->where($qb->expr()->eq('l.program_id', ':project_id'))
      ->setParameter('project_id', $project_id)
      ->groupBy('l.type')
      ->getQuery()
      ->getResult()
    ;

    $counts = [];
    foreach ($results as $row) {
      $counts[(int) $row['type']] = (int) $row['cnt'];
    }

    return $counts;
  }

  /**
   * @return bool true if the like was added, false if it already existed
   */
  public function addLike(Project $project, User $user, int $type): bool
  {
    $entityManager = $this->getEntityManager();
    $entityManager->beginTransaction();

    $obj = new ProjectLike($project, $user, $type);

    try {
      $entityManager->persist($obj);
      $entityManager->flush();
      $entityManager->commit();

      return true;
    } catch (\Exception) {
      if ($entityManager->getConnection()->isTransactionActive()) {
        $entityManager->rollback();
      }

      $entityManager->detach($obj);

      return false;
    }
  }

  public function removeLike(Project $project, User $user, int $type): void
  {
    $qb = $this->createQueryBuilder('l');
    $qb->delete()
      ->where($qb->expr()->eq('l.program_id', ':program_id'))
      ->andWhere($qb->expr()->eq('l.user_id', ':user_id'))
      ->andWhere($qb->expr()->eq('l.type', ':type'))
      ->setParameter(':program_id', $project->getId())
      ->setParameter(':user_id', $user->getId())
      ->setParameter(':type', $type)
    ;

    $qb->getQuery()->execute();
  }

  /**
   * @throws NoResultException
   * @throws NonUniqueResultException
   */
  public function areThereOtherLikeTypes(Project $project, User $user, int $type): bool
  {
    $qb = $this->createQueryBuilder('l');
    $qb->select('count(l)')
      ->where($qb->expr()->eq('l.program_id', ':program_id'))
      ->andWhere($qb->expr()->eq('l.user_id', ':user_id'))
      ->andWhere($qb->expr()->neq('l.type', ':type'))
      ->setParameter(':program_id', $project->getId())
      ->setParameter(':user_id', $user->getId())
      ->setParameter(':type', $type)
    ;

    $count = (int) $qb->getQuery()->getSingleScalarResult();

    return $count > 0;
  }

  /**
   * Get like counts for multiple projects in a single query.
   *
   * @param string[] $project_ids
   *
   * @return array<string, int> map of project_id => like count
   */
  public function getLikeCountsForProjects(array $project_ids): array
  {
    if ([] === $project_ids) {
      return [];
    }

    $qb = $this->createQueryBuilder('l');

    /** @var array<array{program_id: string, cnt: string}> $results */
    $results = $qb
      ->select('l.program_id, COUNT(l) AS cnt')
      ->where($qb->expr()->in('l.program_id', ':ids'))
      ->setParameter('ids', $project_ids)
      ->groupBy('l.program_id')
      ->getQuery()
      ->getResult()
    ;

    $counts = [];
    foreach ($results as $row) {
      $counts[(string) $row['program_id']] = (int) $row['cnt'];
    }

    return $counts;
  }

  /**
   * Get paginated list of users who reacted to a project using cursor-based pagination.
   *
   * @param string      $project_id The project ID
   * @param int|null    $type       Optional reaction type filter
   * @param int         $limit      Maximum number of users to return
   * @param string|null $cursor     User ID to start after (for pagination)
   *
   * @return array{data: array<array{user: User, types: int[], reacted_at: \DateTimeInterface|null}>, next_cursor: string|null, has_more: bool}
   */
  public function getReactionUsersPaginated(string $project_id, ?int $type, int $limit, ?string $cursor): array
  {
    $qb = $this->createQueryBuilder('l');

    $qb
      ->select('DISTINCT l.user_id')
      ->where($qb->expr()->eq('l.program_id', ':project_id'))
      ->setParameter('project_id', $project_id)
      ->orderBy('l.user_id', \SortDirection::Ascending)
    ;

    if (null !== $type) {
      $qb
        ->andWhere($qb->expr()->eq('l.type', ':type'))
        ->setParameter('type', $type)
      ;
    }

    if (null !== $cursor && '' !== $cursor) {
      $qb
        ->andWhere($qb->expr()->gt('l.user_id', ':cursor'))
        ->setParameter('cursor', $cursor)
      ;
    }

    // Page over users, not rows: a user has one row per reaction type. Fetch one extra to check if more exist.
    $qb->setMaxResults($limit + 1);

    /** @var list<string> $user_ids */
    $user_ids = $qb->getQuery()->getSingleColumnResult();

    $has_more = count($user_ids) > $limit;
    if ($has_more) {
      array_pop($user_ids);
    }

    $results = [];
    if ([] !== $user_ids) {
      $likes_qb = $this->createQueryBuilder('l');
      $likes_qb
        ->select('l, u')
        ->join('l.user', 'u')
        ->where($likes_qb->expr()->eq('l.program_id', ':project_id'))
        ->andWhere($likes_qb->expr()->in('l.user_id', ':user_ids'))
        ->setParameter('project_id', $project_id)
        ->setParameter('user_ids', $user_ids)
        ->orderBy('l.user_id', \SortDirection::Ascending)
        ->addOrderBy('l.type', \SortDirection::Ascending)
      ;

      if (null !== $type) {
        $likes_qb
          ->andWhere($likes_qb->expr()->eq('l.type', ':type'))
          ->setParameter('type', $type)
        ;
      }

      /** @var ProjectLike[] $results */
      $results = $likes_qb->getQuery()->getResult();
    }

    // Group reactions by user
    $users_data = [];
    foreach ($results as $like) {
      $user_id = $like->getUser()->getId() ?? throw new \LogicException('User must have an ID.');

      if (!isset($users_data[$user_id])) {
        $users_data[$user_id] = [
          'user' => $like->getUser(),
          'types' => [],
          'reacted_at' => $like->getCreatedAt(),
        ];
      }

      $users_data[$user_id]['types'][] = $like->getType();

      // Keep the most recent reaction time
      $created_at = $like->getCreatedAt();
      if (null !== $created_at && (!$users_data[$user_id]['reacted_at'] instanceof \DateTime || $created_at > $users_data[$user_id]['reacted_at'])) {
        $users_data[$user_id]['reacted_at'] = $created_at;
      }
    }

    $data = array_values($users_data);
    $next_cursor = $has_more && [] !== $data ? end($data)['user']->getId() : null;

    return [
      'data' => $data,
      'next_cursor' => $next_cursor,
      'has_more' => $has_more,
    ];
  }
}
