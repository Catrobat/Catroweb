<?php

declare(strict_types=1);

namespace App\Api\Services\Followers;

use App\Api\Services\Base\AbstractApiLoader;
use App\DB\Entity\User\User;
use App\User\UserManager;
use App\Utils\RequestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;

class FollowersApiLoader extends AbstractApiLoader
{
  // Leaves out the accounts whose profile is not found for the public, see UserManager::canAccessProfile().
  private const string VISIBLE_RELATED_USER_DQL = '(f.enabled = true OR f.scratch_user_id IS NOT NULL) AND f.profile_hidden = false AND f.consent_status NOT IN (:blocked_consent)';

  public function __construct(
    private readonly EntityManagerInterface $entity_manager,
    private readonly ?RequestHelper $app_request = null,
  ) {
  }

  /**
   * @param array{value: string, id: string}|null $cursor
   *
   * @return array{users: list<User>, total_followers: int, total_following: int}
   */
  public function getFollowers(User $user, int $limit, ?array $cursor): array
  {
    return [
      'users' => $this->queryRelatedUsers($user, 'f.following', $limit, $cursor),
      'total_followers' => $this->countRelatedUsers($user, 'f.following'),
      'total_following' => $this->countRelatedUsers($user, 'f.followers'),
    ];
  }

  /**
   * @param array{value: string, id: string}|null $cursor
   *
   * @return array{users: list<User>, total_followers: int, total_following: int}
   */
  public function getFollowing(User $user, int $limit, ?array $cursor): array
  {
    return [
      'users' => $this->queryRelatedUsers($user, 'f.followers', $limit, $cursor),
      'total_followers' => $this->countRelatedUsers($user, 'f.following'),
      'total_following' => $this->countRelatedUsers($user, 'f.followers'),
    ];
  }

  /**
   * @param array{value: string, id: string}|null $cursor
   *
   * @return list<User>
   */
  private function queryRelatedUsers(User $user, string $joinRelation, int $limit, ?array $cursor): array
  {
    $query = $this->createRelatedUsersQueryBuilder($user, $joinRelation)
      ->select('f')
      ->orderBy('f.username', \SortDirection::Ascending)
      ->addOrderBy('f.id', \SortDirection::Ascending)
      ->setMaxResults($limit)
    ;

    if (null !== $cursor) {
      $query->andWhere('f.username > :username OR (f.username = :username AND f.id > :id)')
        ->setParameter('username', $cursor['value'])
        ->setParameter('id', $cursor['id'])
      ;
    }

    /** @var User[] $users */
    $users = $query->getQuery()->getResult();

    return array_values($users);
  }

  public function countFollowers(User $user): int
  {
    return $this->countRelatedUsers($user, 'f.following');
  }

  public function countFollowing(User $user): int
  {
    return $this->countRelatedUsers($user, 'f.followers');
  }

  private function countRelatedUsers(User $user, string $joinRelation): int
  {
    return (int) $this->createRelatedUsersQueryBuilder($user, $joinRelation)
      ->select('COUNT(f.id)')
      ->getQuery()
      ->getSingleScalarResult()
    ;
  }

  /**
   * Leaves out the accounts whose profile is not found for the public, see UserManager::canAccessProfile().
   */
  private function createRelatedUsersQueryBuilder(User $user, string $joinRelation): QueryBuilder
  {
    return $this->entity_manager->createQueryBuilder()
      ->from(User::class, 'f')
      ->join($joinRelation, 'u')
      ->where('u.id = :userId')
      ->andWhere(self::VISIBLE_RELATED_USER_DQL)
      ->setParameter('userId', $user->getId())
      ->setParameter('blocked_consent', UserManager::BLOCKED_CONSENT)
    ;
  }

  /**
   * Returns the set of user IDs (from $user_ids) that $user is following.
   *
   * @param string[] $user_ids
   *
   * @return array<string, true> user_id => true for each followed user
   */
  public function getFollowedUserIds(User $user, array $user_ids): array
  {
    if ([] === $user_ids) {
      return [];
    }

    $qb = $this->entity_manager->createQueryBuilder();
    $rows = $qb->select('f.id AS followed_id')
      ->from(User::class, 'u')
      ->join('u.following', 'f')
      ->where('u.id = :userId')
      ->andWhere('f.id IN (:targetIds)')
      ->setParameter('userId', $user->getId())
      ->setParameter('targetIds', $user_ids)
      ->getQuery()
      ->getArrayResult()
    ;

    $map = [];
    foreach ($rows as $row) {
      $map[(string) $row['followed_id']] = true;
    }

    return $map;
  }

  /**
   * Returns the set of user IDs (from $user_ids) that follow $user.
   *
   * @param string[] $user_ids
   *
   * @return array<string, true> user_id => true for each user that follows $user
   */
  public function getFollowerOfUserIds(User $user, array $user_ids): array
  {
    if ([] === $user_ids) {
      return [];
    }

    $qb = $this->entity_manager->createQueryBuilder();
    $rows = $qb->select('f.id AS follower_id')
      ->from(User::class, 'f')
      ->join('f.following', 'u')
      ->where('u.id = :userId')
      ->andWhere('f.id IN (:targetIds)')
      ->setParameter('userId', $user->getId())
      ->setParameter('targetIds', $user_ids)
      ->getQuery()
      ->getArrayResult()
    ;

    $map = [];
    foreach ($rows as $row) {
      $map[(string) $row['follower_id']] = true;
    }

    return $map;
  }

  /**
   * Batch-count followers for multiple users in a single query.
   *
   * @param string[] $user_ids
   *
   * @return array<string, int> user_id => follower count
   */
  public function getFollowerCountsForUsers(array $user_ids): array
  {
    return $this->getRelatedUserCountsForUsers($user_ids, 'followers');
  }

  /**
   * Batch-count following users for multiple users in a single query.
   *
   * @param string[] $user_ids
   *
   * @return array<string, int> user_id => following count
   */
  public function getFollowingCountsForUsers(array $user_ids): array
  {
    return $this->getRelatedUserCountsForUsers($user_ids, 'following');
  }

  /**
   * @param string[] $user_ids
   *
   * @return array<string, int>
   */
  private function getRelatedUserCountsForUsers(array $user_ids, string $relation): array
  {
    if ([] === $user_ids) {
      return [];
    }

    $qb = $this->entity_manager->createQueryBuilder();
    $rows = $qb->select('u.id AS user_id, COUNT(f.id) AS cnt')
      ->from(User::class, 'u')
      ->leftJoin('u.'.$relation, 'f', Join::WITH, self::VISIBLE_RELATED_USER_DQL)
      ->where('u.id IN (:userIds)')
      ->setParameter('userIds', $user_ids)
      ->setParameter('blocked_consent', UserManager::BLOCKED_CONSENT)
      ->groupBy('u.id')
      ->getQuery()
      ->getArrayResult()
    ;

    $map = [];
    foreach ($rows as $row) {
      $map[(string) $row['user_id']] = (int) $row['cnt'];
    }

    return $map;
  }

  /**
   * Batch-count public projects for multiple users in a single query.
   *
   * @param string[]    $user_ids
   * @param string|null $minor_id the current user if they are a minor: other users' not-for-kids projects don't count
   *
   * @return array<string, int> user_id => project count
   */
  public function getProjectCountsForUsers(array $user_ids, ?string $minor_id = null): array
  {
    if ([] === $user_ids) {
      return [];
    }

    $qb = $this->entity_manager->createQueryBuilder();
    $qb->select('IDENTITY(p.user) AS user_id, COUNT(p.id) AS cnt')
      ->from(\App\DB\Entity\Project\Project::class, 'p')
      ->where('p.user IN (:userIds)')
      ->andWhere('p.visible = true')
      ->andWhere('p.auto_hidden = false')
      ->andWhere('p.private = false')
      ->andWhere('p.has_missing_files = false')
      ->setParameter('userIds', $user_ids)
      ->groupBy('p.user')
    ;
    $include_debug = (null !== $this->app_request && $this->app_request->isDebugBuildRequest())
      || 'dev' === ($_ENV['APP_ENV'] ?? '');
    if (!$include_debug) {
      $qb->andWhere('p.debug_build = false');
    }
    if (null !== $minor_id) {
      $qb->andWhere('p.not_for_kids = 0 OR p.user = :minor_id')->setParameter('minor_id', $minor_id);
    }
    $rows = $qb->getQuery()->getArrayResult();

    $map = [];
    foreach ($rows as $row) {
      $map[(string) $row['user_id']] = (int) $row['cnt'];
    }

    return $map;
  }
}
