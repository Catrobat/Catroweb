<?php

declare(strict_types=1);

namespace App\DB\EntityRepository\Moderation;

use App\DB\Entity\Moderation\ContentModerationAction;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Enum\ContentType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ContentModerationAction>
 */
class ContentModerationActionRepository extends ServiceEntityRepository
{
  public function __construct(ManagerRegistry $managerRegistry)
  {
    parent::__construct($managerRegistry, ContentModerationAction::class);
  }

  /**
   * Counts auto-hide actions targeting a user's content within the last N days.
   * Used to apply a probation penalty to repeat offenders.
   */
  public function countRecentAutoHidesForUser(string $user_id, int $days): int
  {
    $since = new \DateTime()->modify("-{$days} days");

    // Count auto-hide actions on projects owned by this user
    $project_count = (int) $this->getEntityManager()->createQueryBuilder()
      ->select('COUNT(a.id)')
      ->from(ContentModerationAction::class, 'a')
      ->where('a.action = :action')
      ->andWhere('a.content_type = :project_type')
      ->andWhere('a.created_at >= :since')
      ->andWhere('a.content_id IN (SELECT p.id FROM '.Project::class.' p WHERE p.user = :user_id)')
      ->setParameter('action', ContentModerationAction::ACTION_AUTO_HIDDEN)
      ->setParameter('project_type', 'project')
      ->setParameter('since', $since)
      ->setParameter('user_id', $user_id)
      ->getQuery()
      ->getSingleScalarResult()
    ;

    // Count auto-hide actions on comments owned by this user.
    // DQL does not support CAST(... AS string), so we fetch comment ids and compare against string content_id values.
    $comment_id_rows = $this->getEntityManager()->createQueryBuilder()
      ->select('c.id')
      ->from(UserComment::class, 'c')
      ->where('c.user = :user_id')
      ->setParameter('user_id', $user_id)
      ->getQuery()
      ->getScalarResult()
    ;
    $comment_ids = array_map(static fn (array $row): string => (string) $row['id'], $comment_id_rows);

    $comment_count = 0;
    if ([] !== $comment_ids) {
      $comment_count = (int) $this->getEntityManager()->createQueryBuilder()
        ->select('COUNT(a.id)')
        ->from(ContentModerationAction::class, 'a')
        ->where('a.action = :action')
        ->andWhere('a.content_type = :comment_type')
        ->andWhere('a.created_at >= :since')
        ->andWhere('a.content_id IN (:comment_ids)')
        ->setParameter('action', ContentModerationAction::ACTION_AUTO_HIDDEN)
        ->setParameter('comment_type', 'comment')
        ->setParameter('since', $since)
        ->setParameter('comment_ids', $comment_ids)
        ->getQuery()
        ->getSingleScalarResult()
      ;
    }

    // Count auto-hide actions on user profile
    $user_count = (int) $this->getEntityManager()->createQueryBuilder()
      ->select('COUNT(a.id)')
      ->from(ContentModerationAction::class, 'a')
      ->where('a.action = :action')
      ->andWhere('a.content_type = :user_type')
      ->andWhere('a.content_id = :user_id')
      ->andWhere('a.created_at >= :since')
      ->setParameter('action', ContentModerationAction::ACTION_AUTO_HIDDEN)
      ->setParameter('user_type', 'user')
      ->setParameter('user_id', $user_id)
      ->setParameter('since', $since)
      ->getQuery()
      ->getSingleScalarResult()
    ;

    return $project_count + $comment_count + $user_count;
  }

  /**
   * Projects that are kept as evidence (catro:moderation:hold): held themselves, by a held user, or with a comment that
   * is held or by a held user, because deleting the project deletes its comments.
   *
   * @return list<string>
   */
  public function findHeldProjectIds(): array
  {
    $held = "SELECT h.content_id FROM content_moderation_action h WHERE h.content_type = '%s' AND h.action = :hold
      AND NOT EXISTS (SELECT 1 FROM content_moderation_action r WHERE r.content_type = h.content_type AND r.content_id = h.content_id AND r.action = :release AND r.id > h.id)";
    $held_projects = sprintf($held, ContentType::Project->value);
    $held_comments = sprintf($held, ContentType::Comment->value);
    $held_users = sprintf($held, ContentType::User->value);

    return array_map(strval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
      "SELECT p.id FROM program p WHERE p.id IN ({$held_projects}) OR p.user_id IN ({$held_users})
        UNION SELECT c.programId FROM user_comment c WHERE c.programId IS NOT NULL AND (c.id IN ({$held_comments}) OR c.user_id IN ({$held_users}))",
      ['hold' => ContentModerationAction::ACTION_EVIDENCE_HOLD, 'release' => ContentModerationAction::ACTION_EVIDENCE_RELEASED],
    ));
  }
}
