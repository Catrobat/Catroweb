<?php

declare(strict_types=1);

namespace App\Moderation;

use App\DB\Entity\Moderation\ContentReport;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Moderation\ContentModerationActionRepository;
use App\DB\Enum\ContentType;
use App\DB\Enum\ReportState;
use App\Security\Authentication\PasswordSessionService;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

class ContentVisibilityManager
{
  public function __construct(
    private readonly EntityManagerInterface $entity_manager,
    private readonly PasswordSessionService $password_sessions,
    private readonly ContentModerationActionRepository $action_repository,
  ) {
  }

  public function hideContent(ContentType $content_type, string $content_id): void
  {
    $entity = $this->findEntity($content_type, $content_id);
    if (null === $entity) {
      return;
    }

    if ($entity instanceof Project || $entity instanceof UserComment || $entity instanceof Studio) {
      $entity->setAutoHidden(true);
    } else {
      $entity->setProfileHidden(true);
      $entity->markCredentialsChanged();
      $this->hideAllUserContent($entity);
      $this->password_sessions->revokeAll($entity->getUserIdentifier());
    }
  }

  public function showContent(ContentType $content_type, string $content_id): void
  {
    $entity = $this->findEntity($content_type, $content_id);
    if (null === $entity) {
      return;
    }

    // For non-User content, skip restore if the content owner is suspended.
    // This prevents unhiding content belonging to a banned user via report rejection or appeal approval.
    if (ContentType::User !== $content_type) {
      $owner_id = $this->getContentOwnerId($content_type, $content_id);
      if (null !== $owner_id) {
        $owner = $this->entity_manager->find(User::class, $owner_id);
        if ($owner instanceof User && $owner->getProfileHidden()) {
          return;
        }
      }
    }

    if ($entity instanceof Project || $entity instanceof UserComment || $entity instanceof Studio) {
      $entity->setAutoHidden(false);
    } else {
      $entity->setProfileHidden(false);
      $this->restoreUserContentNotIndependentlyReported($entity);
      $this->restoreStudiosNotIndependentlyReported($entity);
    }
  }

  public function isContentHidden(ContentType $content_type, string $content_id): bool
  {
    $entity = $this->findEntity($content_type, $content_id);
    if (null === $entity) {
      return false;
    }

    if ($entity instanceof Project || $entity instanceof UserComment || $entity instanceof Studio) {
      return $entity->getAutoHidden();
    }

    return $entity->getProfileHidden();
  }

  public function getContentOwnerId(ContentType $content_type, string $content_id): ?string
  {
    $entity = $this->findEntity($content_type, $content_id);
    if (null === $entity) {
      return null;
    }

    if ($entity instanceof Project || $entity instanceof UserComment) {
      return $entity->getUser()?->getId();
    }

    if ($entity instanceof User) {
      return $entity->getId();
    }

    return $this->entity_manager
      ->getRepository(StudioUser::class)
      ->findOneBy(
        [
          'studio' => $entity,
          'role' => StudioUser::ROLE_ADMIN,
          'status' => StudioUser::STATUS_ACTIVE,
        ],
        ['created_on' => 'ASC']
      )
      ?->getUser()
      ?->getId()
    ;
  }

  public function getContentName(ContentType $content_type, string $content_id): ?string
  {
    $entity = $this->findEntity($content_type, $content_id);
    if (null === $entity) {
      return null;
    }

    if ($entity instanceof Project || $entity instanceof Studio) {
      return $entity->getName();
    }

    if ($entity instanceof UserComment) {
      $text = (string) $entity->getText();

      return mb_substr($text, 0, 50).(mb_strlen($text) > 50 ? '...' : '');
    }

    return $entity->getUserIdentifier();
  }

  /**
   * For comment content, returns the associated project ID.
   */
  public function getCommentProjectId(string $content_id): ?string
  {
    $comment = $this->entity_manager->find(UserComment::class, $content_id);

    return $comment?->getProject()?->getId();
  }

  /**
   * For comment content, returns the associated project name.
   */
  public function getCommentProjectName(string $content_id): ?string
  {
    $comment = $this->entity_manager->find(UserComment::class, $content_id);

    return $comment?->getProject()?->getName();
  }

  /**
   * For comment content, returns the docs page path the comment is on (null for other comments).
   */
  public function getCommentDocPath(string $content_id): ?string
  {
    return $this->entity_manager->find(UserComment::class, $content_id)?->getDocPath();
  }

  /**
   * For comment content, returns the ID of the studio the comment is in (null for other comments).
   */
  public function getCommentStudioId(string $content_id): ?string
  {
    return $this->entity_manager->find(UserComment::class, $content_id)?->getStudio()?->getId();
  }

  /**
   * Whether the studio page opens: the same rule as StudioController::studioDetails().
   */
  public function hasStudioPage(string $studio_id): bool
  {
    $studio = $this->entity_manager->find(Studio::class, $studio_id);

    return $studio instanceof Studio && !$studio->getAutoHidden() && $studio->isIsEnabled();
  }

  public function isWhitelisted(ContentType $content_type, string $content_id): bool
  {
    $entity = $this->findEntity($content_type, $content_id);
    if (null === $entity) {
      return false;
    }

    if ($entity instanceof Project) {
      return $entity->getApproved() || ($entity->getUser()?->isApproved() ?? false);
    }

    if ($entity instanceof UserComment) {
      return $entity->getUser()?->isApproved() ?? false;
    }

    if ($entity instanceof User) {
      return $entity->isApproved();
    }

    return false;
  }

  public function contentExists(ContentType $content_type, string $content_id): bool
  {
    return null !== $this->findEntity($content_type, $content_id);
  }

  /** Deleted by its owner or removed by an admin: the row stays, but there is nothing left to moderate. */
  public function isRemoved(ContentType $content_type, string $content_id): bool
  {
    $entity = $this->findEntity($content_type, $content_id);

    return ($entity instanceof Project && !$entity->getVisible())
      || ($entity instanceof UserComment && $entity->getIsDeleted());
  }

  /**
   * Hides all projects, comments and owned studios of a user (used during ban cascade).
   *
   * Projects and studios are changed through their entities, not a bulk UPDATE, so the FOSElastica listener re-indexes
   * them on flush; a bulk UPDATE would leave the search index showing them as visible.
   */
  private function hideAllUserContent(User $user): void
  {
    // ponytail: loads every project of the user; batch with toIterable()/clear() if banned accounts with
    // thousands of projects make this slow.
    foreach ($this->entity_manager->getRepository(Project::class)->findBy(['user' => $user, 'auto_hidden' => false]) as $project) {
      $project->setAutoHidden(true);
    }

    foreach ($this->findStudiosOwnedBy($user) as $studio) {
      $studio->setAutoHidden(true);
    }

    $this->entity_manager->createQueryBuilder()
      ->update(UserComment::class, 'c')
      ->set('c.auto_hidden', ':target')
      ->set('c.auto_hidden_at', ':now')
      ->where('c.user = :user')
      ->andWhere('c.auto_hidden = :current')
      ->setParameter('target', true)
      ->setParameter('now', new \DateTime(), Types::DATETIME_MUTABLE)
      ->setParameter('current', false)
      ->setParameter('user', $user)
      ->getQuery()
      ->execute()
    ;
  }

  /**
   * Restores auto_hidden content for a user, but skips content that was hidden for
   * its own sake (see findIndependentlyHiddenIds()) and not only by the ban.
   */
  private function restoreUserContentNotIndependentlyReported(User $user): void
  {
    $content_type_map = [
      Project::class => ['alias' => 'p', 'content_type' => ContentType::Project->value],
      UserComment::class => ['alias' => 'c', 'content_type' => ContentType::Comment->value],
    ];

    foreach ($content_type_map as $entity_class => $config) {
      $alias = $config['alias'];

      // Get this user's hidden content IDs first, then check which have active reports.
      // This scopes the report query to only the user's content instead of all reported content globally.
      $user_content_ids = $this->entity_manager->createQueryBuilder()
        ->select($alias.'.id')
        ->from($entity_class, $alias)
        ->where($alias.'.user = :user')
        ->andWhere($alias.'.auto_hidden = :hidden')
        ->setParameter('user', $user)
        ->setParameter('hidden', true)
        ->getQuery()
        ->getSingleColumnResult()
      ;

      if ([] === $user_content_ids) {
        continue;
      }

      // Entities and ContentReport both store UUIDs as strings.
      $string_ids = array_values(array_map(strval(...), $user_content_ids));

      $reported_ids = $this->findIndependentlyHiddenIds($config['content_type'], $string_ids);

      if (Project::class === $entity_class) {
        // Through the entities so the search index follows (see hideAllUserContent()).
        $restore_ids = array_values(array_diff($string_ids, $reported_ids));
        if ([] !== $restore_ids) {
          foreach ($this->entity_manager->getRepository(Project::class)->findBy(['id' => $restore_ids]) as $project) {
            $project->setAutoHidden(false);
          }
        }

        continue;
      }

      $qb = $this->entity_manager->createQueryBuilder()
        ->update($entity_class, $alias)
        ->set($alias.'.auto_hidden', ':target')
        ->set($alias.'.auto_hidden_at', 'NULL')
        ->where($alias.'.user = :user')
        ->andWhere($alias.'.auto_hidden = :current')
        ->setParameter('target', false)
        ->setParameter('current', true)
        ->setParameter('user', $user)
      ;

      if ([] !== $reported_ids) {
        $qb->andWhere($qb->expr()->notIn($alias.'.id', ':reported_ids'))
          ->setParameter('reported_ids', $reported_ids)
        ;
      }

      $qb->getQuery()->execute();
    }
  }

  /**
   * Which of the hidden content stays hidden when its owner is unbanned: what has a pending report, or an accepted one
   * whose decision still stands. An approved appeal lifts it, also if the owner was banned at that time.
   *
   * @param list<string> $content_ids
   *
   * @return list<string>
   */
  private function findIndependentlyHiddenIds(string $content_type, array $content_ids): array
  {
    $find_reported = fn (ReportState $state): array => array_map(
      strval(...),
      $this->entity_manager->createQueryBuilder()
        ->select('r.content_id')
        ->from(ContentReport::class, 'r')
        ->where('r.content_type = :content_type')
        ->andWhere('r.content_id IN (:content_ids)')
        ->andWhere('r.state = :state')
        ->setParameter('content_type', $content_type)
        ->setParameter('content_ids', $content_ids)
        ->setParameter('state', $state->value)
        ->groupBy('r.content_id')
        ->getQuery()
        ->getSingleColumnResult(),
    );

    $accepted_ids = array_filter(
      $find_reported(ReportState::Accepted),
      fn (string $id): bool => !$this->action_repository->isReportedHideLifted($content_type, $id),
    );

    return array_values(array_unique([...$find_reported(ReportState::New), ...$accepted_ids]));
  }

  /**
   * Studios whose owner is the user — the same earliest-active-admin rule getContentOwnerId() applies, so a
   * studio the user only co-administers stays visible.
   *
   * @return array<Studio>
   */
  private function findStudiosOwnedBy(User $user): array
  {
    $admin_memberships = $this->entity_manager->getRepository(StudioUser::class)->findBy([
      'user' => $user,
      'role' => StudioUser::ROLE_ADMIN,
      'status' => StudioUser::STATUS_ACTIVE,
    ]);

    $studios = [];
    foreach ($admin_memberships as $membership) {
      $studio = $membership->getStudio();
      if ($user->getId() === $this->getContentOwnerId(ContentType::Studio, (string) $studio->getId())) {
        $studios[] = $studio;
      }
    }

    return $studios;
  }

  /**
   * Unhides the user's studios hidden by the ban, except those hidden for their own sake.
   */
  private function restoreStudiosNotIndependentlyReported(User $user): void
  {
    $hidden = array_filter($this->findStudiosOwnedBy($user), static fn (Studio $studio): bool => $studio->getAutoHidden());
    if ([] === $hidden) {
      return;
    }

    $reported_ids = $this->findIndependentlyHiddenIds(
      ContentType::Studio->value,
      array_values(array_map(static fn (Studio $studio): string => (string) $studio->getId(), $hidden)),
    );

    foreach ($hidden as $studio) {
      if (!in_array($studio->getId(), $reported_ids, true)) {
        $studio->setAutoHidden(false);
      }
    }
  }

  private function findEntity(ContentType $content_type, string $content_id): Project|UserComment|User|Studio|null
  {
    return match ($content_type) {
      ContentType::Project => $this->entity_manager->find(Project::class, $content_id),
      ContentType::Comment => $this->entity_manager->find(UserComment::class, $content_id),
      ContentType::User => $this->entity_manager->find(User::class, $content_id),
      ContentType::Studio => $this->entity_manager->find(Studio::class, $content_id),
    };
  }
}
