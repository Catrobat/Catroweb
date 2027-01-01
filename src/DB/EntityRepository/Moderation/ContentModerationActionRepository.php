<?php

declare(strict_types=1);

namespace App\DB\EntityRepository\Moderation;

use App\DB\Entity\Moderation\ContentModerationAction;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Enum\AppealState;
use App\DB\Enum\ContentType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ContentModerationAction>
 */
class ContentModerationActionRepository extends ServiceEntityRepository
{
  /** DQL condition on the audit row a: no rejected report or approved appeal overturned it since. */
  private const string NOT_OVERTURNED_DQL = 'NOT EXISTS (SELECT o.id FROM '.ContentModerationAction::class.' o
    WHERE o.content_type = a.content_type AND o.content_id = a.content_id AND o.action IN (:overturning) AND o.id > a.id)';

  private const array OVERTURNING_ACTIONS = [
    ContentModerationAction::ACTION_ADMIN_REVERSED,
    ContentModerationAction::ACTION_APPEAL_APPROVED,
  ];

  public function __construct(ManagerRegistry $managerRegistry)
  {
    parent::__construct($managerRegistry, ContentModerationAction::class);
  }

  /**
   * Whether content that is hidden now was hidden by an admin (or the account banned), and not by the community. A plain
   * warning hides nothing. Same rule as catro:moderation:purge-hidden, except for bans made with raw SQL that left no
   * row: an account that the community did not hide counts as banned.
   */
  public function isHiddenByAdmin(string $content_type, string $content_id): bool
  {
    $hide_actions = [
      ContentModerationAction::ACTION_ADMIN_CONFIRMED,
      ContentModerationAction::ACTION_ADMIN_HIDE_WARNED,
      ContentModerationAction::ACTION_ADMIN_BANNED,
    ];
    $restore_actions = [
      ContentModerationAction::ACTION_ADMIN_REVERSED,
      ContentModerationAction::ACTION_APPEAL_APPROVED,
    ];

    // An automatic flag can be written after an admin's hide (image scans run later); it doesn't replace it.
    if (in_array($this->findLatestAction($content_type, $content_id, [...$hide_actions, ...$restore_actions]), $hide_actions, true)) {
      return true;
    }

    return ContentType::User->value === $content_type
      && ContentModerationAction::ACTION_AUTO_HIDDEN !== $this->findLatestAction($content_type, $content_id, [ContentModerationAction::ACTION_AUTO_HIDDEN, ...$restore_actions]);
  }

  /**
   * Whether an accepted report doesn't keep its content hidden: an approved appeal or a later decision lifted the hide,
   * or the admin only sent a warning. Without any row (older reports) the hide counts as standing.
   */
  public function isReportedHideLifted(string $content_type, string $content_id): bool
  {
    $latest = $this->findLatestAction($content_type, $content_id, [
      ContentModerationAction::ACTION_AUTO_HIDDEN,
      ContentModerationAction::ACTION_ADMIN_CONFIRMED,
      ContentModerationAction::ACTION_ADMIN_HIDE_WARNED,
      ContentModerationAction::ACTION_ADMIN_REVERSED,
      ContentModerationAction::ACTION_APPEAL_APPROVED,
    ]);
    if (null === $latest) {
      return null !== $this->findLatestAction($content_type, $content_id, [ContentModerationAction::ACTION_ADMIN_WARNED]);
    }

    return in_array($latest, [ContentModerationAction::ACTION_ADMIN_REVERSED, ContentModerationAction::ACTION_APPEAL_APPROVED], true);
  }

  /**
   * @param list<string> $actions
   */
  private function findLatestAction(string $content_type, string $content_id, array $actions): ?string
  {
    return $this->findOneBy(['content_type' => $content_type, 'content_id' => $content_id, 'action' => $actions], ['id' => 'DESC'])?->getAction();
  }

  /**
   * Counts auto-hide actions targeting a user's content within the last N days, except overturned ones.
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
      ->andWhere(self::NOT_OVERTURNED_DQL)
      ->setParameter('overturning', self::OVERTURNING_ACTIONS)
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
        ->andWhere(self::NOT_OVERTURNED_DQL)
        ->setParameter('overturning', self::OVERTURNING_ACTIONS)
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
      ->andWhere(self::NOT_OVERTURNED_DQL)
      ->setParameter('overturning', self::OVERTURNING_ACTIONS)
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
  public function findEvidenceHeldProjectIds(): array
  {
    $held = "SELECT h.content_id FROM content_moderation_action h WHERE h.content_type = '%s' AND h.action = :hold
      AND NOT EXISTS (SELECT 1 FROM content_moderation_action r WHERE r.content_type = h.content_type AND r.content_id = h.content_id AND r.action = :release AND r.id > h.id)";
    $held_projects = sprintf($held, ContentType::Project->value);
    $held_comments = sprintf($held, ContentType::Comment->value);
    $held_users = sprintf($held, ContentType::User->value);

    return array_map(strval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
      "SELECT p.id FROM program p WHERE p.id IN ({$held_projects}) OR p.user_id IN ({$held_users})
        UNION SELECT c.programId FROM user_comment c WHERE c.programId IS NOT NULL AND (c.id IN ({$held_comments}) OR c.user_id IN ({$held_users}))",
      [
        'hold' => ContentModerationAction::ACTION_EVIDENCE_HOLD,
        'release' => ContentModerationAction::ACTION_EVIDENCE_RELEASED,
      ],
    ));
  }

  /**
   * Projects that must not be removed: kept as evidence, or their hide, or their owner's ban, has a pending appeal,
   * so they must still be there when it is approved.
   *
   * @return list<string>
   */
  public function findHeldProjectIds(): array
  {
    $appealed = array_map(strval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
      'SELECT a.content_id FROM content_appeal a WHERE a.content_type = :project AND a.state = :pending
        UNION SELECT p.id FROM content_appeal a JOIN program p ON p.user_id = a.content_id WHERE a.content_type = :user AND a.state = :pending',
      [
        'pending' => AppealState::Pending->value,
        'project' => ContentType::Project->value,
        'user' => ContentType::User->value,
      ],
    ));

    return array_values(array_unique([...$this->findEvidenceHeldProjectIds(), ...$appealed]));
  }
}
