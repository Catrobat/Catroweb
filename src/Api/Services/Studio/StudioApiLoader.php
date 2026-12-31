<?php

declare(strict_types=1);

namespace App\Api\Services\Studio;

use App\Api\Services\Base\AbstractApiLoader;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioActivity;
use App\DB\Entity\Studio\StudioInvite;
use App\DB\Entity\Studio\StudioJoinRequest;
use App\DB\Entity\Studio\StudioProject;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Studios\StudioProjectRepository;
use App\Storage\ScreenshotRepository;
use App\Studio\StudioManager;
use App\User\UserManager;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

class StudioApiLoader extends AbstractApiLoader
{
  public function __construct(
    private readonly StudioManager $studio_manager,
    private readonly EntityManagerInterface $entity_manager,
    private readonly UserManager $user_manager,
    private readonly ScreenshotRepository $screenshot_repository,
  ) {
  }

  public function loadVisibleStudio(string $id): ?Studio
  {
    $studio = $this->studio_manager->findStudioById($id);

    if (!$studio instanceof Studio || $studio->getAutoHidden() || !$studio->isIsEnabled()) {
      return null;
    }

    return $studio;
  }

  /**
   * Active membership only: a banned row grants nothing.
   */
  public function loadStudioUser(?User $user, Studio $studio): ?StudioUser
  {
    $studio_user = $this->studio_manager->findStudioUser($user, $studio);

    return true === $studio_user?->isActive() ? $studio_user : null;
  }

  /**
   * Any membership row, banned included.
   */
  public function loadStudioUserAnyStatus(?User $user, Studio $studio): ?StudioUser
  {
    return $this->studio_manager->findStudioUser($user, $studio);
  }

  /**
   * Newest first; continues after $cursor, the last studio of the previous page.
   *
   * @param array{date: \DateTimeImmutable, id: string}|null $cursor
   *
   * @return array{studios: Studio[], has_more: bool}
   */
  public function loadStudiosPage(int $limit, ?array $cursor): array
  {
    $qb = $this->entity_manager->createQueryBuilder();
    $qb->select('s')
      ->from(Studio::class, 's')
      ->where('s.auto_hidden = false')
      ->andWhere('s.is_enabled = true')
      ->orderBy('s.created_on', \SortDirection::Descending)
      ->addOrderBy('s.id', \SortDirection::Descending)
      ->setMaxResults($limit + 1)
    ;

    if (null !== $cursor) {
      $qb->andWhere('s.created_on < :cursor_date OR (s.created_on = :cursor_date AND s.id < :cursor_id)')
        ->setParameter('cursor_date', $cursor['date'])
        ->setParameter('cursor_id', $cursor['id'])
      ;
    }

    /** @var Studio[] $studios */
    $studios = $qb->getQuery()->getResult();

    $has_more = count($studios) > $limit;
    if ($has_more) {
      array_pop($studios);
    }

    return [
      'studios' => $studios,
      'has_more' => $has_more,
    ];
  }

  /**
   * The active list is ordered by (created_on, id) and continues after $cursor, the last member of the previous page;
   * the banned list is ordered by id alone and continues after $cursor_id.
   *
   * @param array{date: \DateTimeImmutable, id: string}|null $cursor
   *
   * @return array{members: StudioUser[], has_more: bool}
   */
  public function loadMembersPage(Studio $studio, int $limit, ?string $cursor_id, string $status = StudioUser::STATUS_ACTIVE, ?array $cursor = null): array
  {
    $qb = $this->entity_manager->createQueryBuilder();
    $qb->select('su')
      ->addSelect('u')
      ->from(StudioUser::class, 'su')
      ->leftJoin('su.user', 'u')
      ->where('su.studio = :studio')
      ->andWhere('su.status = :status')
      ->setParameter('studio', $studio)
      ->setParameter('status', $status)
      ->orderBy('su.created_on', \SortDirection::Ascending)
      ->addOrderBy('su.id', \SortDirection::Ascending)
      ->setMaxResults($limit + 1)
    ;

    if (StudioUser::STATUS_BANNED === $status) {
      $qb->orderBy('su.id', \SortDirection::Ascending);
      if (null !== $cursor_id) {
        $qb->andWhere('su.id > :cursor_id')->setParameter('cursor_id', $cursor_id);
      }
    } elseif (null !== $cursor) {
      // The cursor carries the date, so it still works when that member has left since.
      $qb->andWhere('su.created_on > :cursor_date OR (su.created_on = :cursor_date AND su.id > :cursor_id)')
        ->setParameter('cursor_date', $cursor['date'])
        ->setParameter('cursor_id', $cursor['id'])
      ;
    }

    /** @var StudioUser[] $members */
    $members = $qb->getQuery()->getResult();

    $has_more = count($members) > $limit;
    if ($has_more) {
      array_pop($members);
    }

    return [
      'members' => $members,
      'has_more' => $has_more,
    ];
  }

  /**
   * Newest first; continues after $cursor, the last studio project of the previous page.
   *
   * @param array{date: \DateTimeImmutable, id: string}|null $cursor
   * @param User|null                                        $viewer sees their own hidden/private projects; minors only see not-for-kids projects they own
   *
   * @return array{projects: StudioProject[], has_more: bool}
   */
  public function loadProjectsPage(Studio $studio, int $limit, ?array $cursor, ?User $viewer = null): array
  {
    $qb = $this->entity_manager->createQueryBuilder();
    $qb->select('sp')
      ->addSelect('u, p, pu')
      ->from(StudioProject::class, 'sp')
      ->leftJoin('sp.user', 'u')
      ->leftJoin('sp.project', 'p')
      ->leftJoin('p.user', 'pu')
      ->where('sp.studio = :studio')
      ->setParameter('studio', $studio)
      ->orderBy('sp.created_on', \SortDirection::Descending)
      ->addOrderBy('sp.id', \SortDirection::Descending)
      ->setMaxResults($limit + 1)
    ;

    StudioProjectRepository::applyViewerVisibility($qb, $viewer);

    if (null !== $cursor) {
      // The cursor carries the date, so it still works when that project has been removed since.
      $qb->andWhere('sp.created_on < :cursor_date OR (sp.created_on = :cursor_date AND sp.id < :cursor_id)')
        ->setParameter('cursor_date', $cursor['date'])
        ->setParameter('cursor_id', (int) $cursor['id'])
      ;
    }

    /** @var StudioProject[] $projects */
    $projects = $qb->getQuery()->getResult();

    $has_more = count($projects) > $limit;
    if ($has_more) {
      array_pop($projects);
    }

    return [
      'projects' => $projects,
      'has_more' => $has_more,
    ];
  }

  /**
   * Last joined first; continues after $cursor, the membership of the last studio of the previous page.
   *
   * @param array{date: \DateTimeImmutable, id: string}|null $cursor
   *
   * @return array{studios: Studio[], total: int, has_more: bool}
   */
  public function loadUserStudiosPage(User $user, int $limit, ?array $cursor, bool $include_private = false): array
  {
    $qb = $this->entity_manager->createQueryBuilder();
    $qb->select('s')
      ->from(Studio::class, 's')
      ->join(StudioUser::class, 'su', 'ON', 'su.studio = s')
      ->where('su.user = :user')
      ->andWhere('su.status = :status')
      ->andWhere('s.auto_hidden = false')
      ->andWhere('s.is_enabled = true')
      ->setParameter('user', $user)
      ->setParameter('status', StudioUser::STATUS_ACTIVE)
    ;

    if (!$include_private) {
      $qb->andWhere('s.is_public = true');
    }

    $qb->orderBy('su.created_on', \SortDirection::Descending)
      ->addOrderBy('su.id', \SortDirection::Descending)
      ->setMaxResults($limit + 1)
    ;

    if (null !== $cursor) {
      // The cursor carries the date, so it still works when the user has left that studio since.
      $qb->andWhere('su.created_on < :cursor_date OR (su.created_on = :cursor_date AND su.id < :cursor_id)')
        ->setParameter('cursor_date', $cursor['date'])
        ->setParameter('cursor_id', $cursor['id'])
      ;
    }

    /** @var Studio[] $studios */
    $studios = $qb->getQuery()->getResult();

    $has_more = count($studios) > $limit;
    if ($has_more) {
      array_pop($studios);
    }

    $totalQb = $this->entity_manager->createQueryBuilder();
    $totalQb->select('COUNT(su.id)')
      ->from(StudioUser::class, 'su')
      ->join('su.studio', 's')
      ->where('su.user = :user')
      ->andWhere('su.status = :status')
      ->andWhere('s.auto_hidden = false')
      ->andWhere('s.is_enabled = true')
      ->setParameter('user', $user)
      ->setParameter('status', StudioUser::STATUS_ACTIVE)
    ;

    if (!$include_private) {
      $totalQb->andWhere('s.is_public = true');
    }

    $total = (int) $totalQb->getQuery()->getSingleScalarResult();

    return [
      'studios' => $studios,
      'total' => $total,
      'has_more' => $has_more,
    ];
  }

  public function loadUserById(string $id): ?User
  {
    return $this->user_manager->findOneBy(['id' => $id]);
  }

  /**
   * @return array{activities: StudioActivity[], has_more: bool}
   */
  public function loadActivitiesPage(Studio $studio, int $limit, ?string $cursor_id): array
  {
    $qb = $this->entity_manager->createQueryBuilder();
    $qb->select('a')
      ->addSelect('au')
      ->from(StudioActivity::class, 'a')
      ->leftJoin('a.user', 'au')
      ->where('a.studio = :studio')
      ->setParameter('studio', $studio)
      ->orderBy('a.created_on', \SortDirection::Descending)
      ->addOrderBy('a.id', \SortDirection::Descending)
      ->setMaxResults($limit + 1)
    ;

    if (null !== $cursor_id) {
      $this->continueAfter($qb, 'a', StudioActivity::class, 'created_on', $cursor_id, 'DESC');
    }

    /** @var StudioActivity[] $activities */
    $activities = $qb->getQuery()->getResult();

    $has_more = count($activities) > $limit;
    if ($has_more) {
      array_pop($activities);
    }

    return [
      'activities' => $activities,
      'has_more' => $has_more,
    ];
  }

  /**
   * @return list<array{id: string|null, name: string, in_studio: bool, screenshot_small: string|null}>
   */
  public function loadUserProjectsWithStudioFlag(User $user, Studio $studio): array
  {
    $user_projects = $this->studio_manager->getUserProjects($user);

    // Load all studio project IDs for this studio in one query to avoid N+1
    $qb = $this->entity_manager->createQueryBuilder();
    $studioProjectIds = $qb->select('IDENTITY(sp.project)')
      ->from(StudioProject::class, 'sp')
      ->where('sp.studio = :studio')
      ->setParameter('studio', $studio)
      ->getQuery()
      ->getSingleColumnResult()
    ;

    $projects = [];
    foreach ($user_projects as $project) {
      $projectId = $project->getId();
      $projects[] = [
        'id' => $projectId,
        'name' => $project->getName(),
        'in_studio' => in_array($projectId, $studioProjectIds, true),
        'screenshot_small' => null !== $projectId ? '/'.$this->screenshot_repository->getThumbnailWebPath($projectId) : null,
      ];
    }

    return $projects;
  }

  /**
   * @return array{join_requests: StudioJoinRequest[], has_more: bool}
   */
  public function loadPendingJoinRequestsPage(Studio $studio, int $limit, ?\DateTimeInterface $cursor_date, ?string $cursor_id): array
  {
    $qb = $this->entity_manager->createQueryBuilder();
    $qb->select('jr')
      ->addSelect('jru')
      ->from(StudioJoinRequest::class, 'jr')
      ->leftJoin('jr.user', 'jru')
      ->where('jr.studio = :studio')
      ->andWhere('jr.status = :status')
      ->setParameter('studio', $studio)
      ->setParameter('status', StudioJoinRequest::STATUS_PENDING)
      ->orderBy('jr.created_at', \SortDirection::Ascending)
      ->addOrderBy('jr.id', \SortDirection::Ascending)
      ->setMaxResults($limit + 1)
    ;

    if (null !== $cursor_date && null !== $cursor_id) {
      // created_at is stored in UTC (utc_datetime), whatever PHP's default timezone is.
      $qb->andWhere('jr.created_at > :cursor_date OR (jr.created_at = :cursor_date AND jr.id > :cursor_id)')
        ->setParameter('cursor_date', \DateTime::createFromInterface($cursor_date), 'utc_datetime')
        ->setParameter('cursor_id', $cursor_id)
      ;
    }

    /** @var StudioJoinRequest[] $joinRequests */
    $joinRequests = $qb->getQuery()->getResult();

    $has_more = count($joinRequests) > $limit;
    if ($has_more) {
      array_pop($joinRequests);
    }

    return [
      'join_requests' => $joinRequests,
      'has_more' => $has_more,
    ];
  }

  /**
   * @return StudioInvite[]
   */
  public function loadStudioInvites(Studio $studio): array
  {
    return $this->studio_manager->findStudioInvites($studio);
  }

  public function loadStudioInviteById(string $id): ?StudioInvite
  {
    return $this->entity_manager->getRepository(StudioInvite::class)->find($id);
  }

  public function loadUsableStudioInvite(string $code): ?StudioInvite
  {
    return $this->studio_manager->findUsableStudioInvite($code);
  }

  public function loadJoinRequestById(string $id): ?StudioJoinRequest
  {
    return $this->studio_manager->findJoinRequestById($id);
  }

  public function loadStudioComment(string $comment_id): ?UserComment
  {
    return $this->studio_manager->findStudioCommentById($comment_id);
  }

  /**
   * Newest first; continues after $cursor, the last comment of the previous page.
   *
   * @param array{date: \DateTimeImmutable, id: string}|null $cursor
   *
   * @return array{comments: UserComment[], has_more: bool}
   */
  public function loadCommentsPage(Studio $studio, int $limit, ?array $cursor): array
  {
    $qb = $this->entity_manager->createQueryBuilder();
    $qb->select('c')
      ->addSelect('cu')
      ->from(UserComment::class, 'c')
      ->leftJoin('c.user', 'cu')
      // Replies are listed too; a reply to a hidden or deleted comment would quote it out of context.
      ->leftJoin(UserComment::class, 'parent', 'ON', 'parent.id = c.parent_id')
      ->where('c.studio = :studio')
      ->andWhere('c.auto_hidden = false')
      ->andWhere('c.is_deleted = false')
      ->andWhere('c.parent_id IS NULL OR (parent.auto_hidden = false AND parent.is_deleted = false)')
      ->setParameter('studio', $studio)
      ->orderBy('c.uploadDate', \SortDirection::Descending)
      ->addOrderBy('c.id', \SortDirection::Descending)
      ->setMaxResults($limit + 1)
    ;

    if (null !== $cursor) {
      // The cursor carries the date, so it still works when that comment has been deleted since.
      $qb->andWhere('c.uploadDate < :cursor_date OR (c.uploadDate = :cursor_date AND c.id < :cursor_id)')
        ->setParameter('cursor_date', $cursor['date'])
        ->setParameter('cursor_id', $cursor['id'])
      ;
    }

    /** @var UserComment[] $comments */
    $comments = $qb->getQuery()->getResult();

    $has_more = count($comments) > $limit;
    if ($has_more) {
      array_pop($comments);
    }

    return [
      'comments' => $comments,
      'has_more' => $has_more,
    ];
  }

  /**
   * Continues a list ordered by ($date_field, id) after the row the cursor names. The cursor stays that row's id,
   * but ids are random UUIDs, so the position comes from the row's date with the id only breaking ties.
   *
   * @param class-string $entity
   */
  private function continueAfter(QueryBuilder $qb, string $alias, string $entity, string $date_field, string $cursor_id, string $direction): void
  {
    $cursor_date = $this->entity_manager->createQueryBuilder()
      ->select('cursor_row.'.$date_field)
      ->from($entity, 'cursor_row')
      ->where('cursor_row.id = :id')
      ->setParameter('id', $cursor_id)
      ->getQuery()
      ->getOneOrNullResult(AbstractQuery::HYDRATE_SINGLE_SCALAR)
    ;
    $after = 'ASC' === $direction ? '>' : '<';

    if (null === $cursor_date) {
      // The cursor row is gone; an id comparison is the best remaining guess.
      $qb->andWhere(sprintf('%s.id %s :cursor_id', $alias, $after))->setParameter('cursor_id', $cursor_id);

      return;
    }

    $qb->andWhere(sprintf('%1$s.%2$s %3$s :cursor_date OR (%1$s.%2$s = :cursor_date AND %1$s.id %3$s :cursor_id)', $alias, $date_field, $after))
      ->setParameter('cursor_date', $cursor_date)
      ->setParameter('cursor_id', $cursor_id)
    ;
  }
}
