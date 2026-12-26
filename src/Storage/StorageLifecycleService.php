<?php

declare(strict_types=1);

namespace App\Storage;

use App\DB\Entity\FeaturedBanner;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Special\ExampleProject;
use App\DB\Entity\Project\Special\FeaturedProject;
use App\DB\Entity\User\Notifications\ProjectDeletedNotification;
use App\DB\Entity\User\Notifications\ProjectExpiringNotification;
use App\DB\Entity\User\Notifications\ProjectFilesLostNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Moderation\ContentModerationActionRepository;
use App\Project\CatrobatFile\ProjectFileRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class StorageLifecycleService
{
  private const int BATCH_SIZE = 100;

  public const int PROTECTED_DAYS = -1;
  public const int HIDDEN_DAYS = 0;
  public const int ACTIVE_DAYS = 365;
  public const int STANDARD_DAYS = 90;
  public const int SHORT_DAYS = 30;
  public const int DEBUG_DAYS = 7;

  public const float DISK_WARN_THRESHOLD = 0.70;
  public const float DISK_PRESSURE_THRESHOLD = 0.85;
  public const float DISK_CRITICAL_THRESHOLD = 0.95;

  private const int ACTIVE_DOWNLOAD_MINIMUM = 10;

  /** Days between the expiry warning and the deletion. */
  public const int EXPIRY_WARNING_DAYS = 7;

  /** Days a warning counts for a project that disk pressure made overdue. An older one is stale: the pressure was gone. */
  public const int EXPIRY_WARNING_VALID_DAYS = 14;

  /** Days an owner has to re-upload a project whose files were lost, counted from the lost-files notice. */
  public const int LOST_FILES_GRACE_DAYS = 14;

  /** @var array<string, true>|null ids of the projects a featured, example or banner entry points at */
  private ?array $protected_project_ids = null;

  public function __construct(
    private readonly EntityManagerInterface $entity_manager,
    private readonly ProjectFileRepository $file_repository,
    private readonly ScreenshotRepository $screenshot_repository,
    private readonly LoggerInterface $logger,
    private readonly ContentModerationActionRepository $moderation_actions,
    private readonly ManagerRegistry $doctrine,
    #[Autowire('%catrobat.file.storage.dir%')]
    private readonly string $storage_dir = '',
  ) {
  }

  /**
   * Returns the number of days remaining before a project expires and its expiry date, at the current disk usage.
   * Returns -1 for protected (never expires), 0 for pending immediate deletion.
   * Both count in whole days.
   *
   * @return array{remaining: int, tier: int, expiry: ?\DateTime}
   */
  public function getRetentionInfo(Project $project): array
  {
    $tier = $this->getRetentionTier($project);
    if (self::PROTECTED_DAYS === $tier) {
      return ['remaining' => $tier, 'tier' => $tier, 'expiry' => null];
    }

    $disk_ratio = '' !== $this->storage_dir ? $this->getDiskUsageRatio($this->storage_dir) : 0.0;
    $expiry = $this->getExpiryDate($project, $tier, $disk_ratio)->setTime(0, 0);
    if (self::HIDDEN_DAYS === $tier) {
      return ['remaining' => $tier, 'tier' => $tier, 'expiry' => $expiry];
    }

    $remaining = (int) (new \DateTime('today'))->diff($expiry)->format('%r%a');

    return ['remaining' => max(0, $remaining), 'tier' => $tier, 'expiry' => $expiry];
  }

  /**
   * Returns when a project of an expiring tier runs out, at the given disk usage.
   * Retention counts from the upload. ACTIVE projects also get theirs from the owner's last login. If only the login
   * makes them active, an upload after it gives them the days of the tier they drop to once the login is too old.
   */
  public function getExpiryDate(Project $project, int $tier, float $disk_ratio = 0.0): \DateTime
  {
    $last_login = self::ACTIVE_DAYS === $tier ? $project->getUser()?->getLastLogin() : null;
    $upload_tier = self::ACTIVE_DAYS === $tier && $project->getDownloads() < self::ACTIVE_DOWNLOAD_MINIMUM
      ? $this->getInactiveTier($project)
      : $tier;

    $expiry = $this->addRetention($project->getUploadedAt(), $upload_tier, $disk_ratio);

    return $last_login instanceof \DateTime ? max($expiry, $this->addRetention($last_login, $tier, $disk_ratio)) : $expiry;
  }

  /**
   * True if the deadline of a visible project is past. Disk pressure can move it there at once, and a project can
   * wait behind one that failed to delete: its owner may never have been warned a week before, see EXPIRY_WARNING_DAYS.
   * Hidden projects go at once, the owner can't see them anyway.
   */
  private function isOverdue(int $tier, \DateTime $expiry, \DateTime $now): bool
  {
    return self::HIDDEN_DAYS !== $tier && $expiry < $now;
  }

  /**
   * The earliest creation time of a warning that is about the current, overdue deadline. The warning of the daily run
   * can come a day early (it counts whole days), see sendExpiryWarnings().
   */
  private function getOverdueWarningSince(Project $project, \DateTime $expiry, \DateTime $now): \DateTime
  {
    return max(
      (clone $expiry)->modify('-'.(self::EXPIRY_WARNING_DAYS + 1).' days'),
      (clone $now)->modify('-'.self::EXPIRY_WARNING_VALID_DAYS.' days'),
      $project->getUploadedAt(),
    );
  }

  /**
   * Whether the owner got an expiry warning in [$since, $until] (no upper bound if null).
   */
  private function hasExpiryWarning(Project $project, User $user, \DateTime $since, ?\DateTime $until = null): bool
  {
    $query = $this->entity_manager->createQueryBuilder()
      ->select('COUNT(n.id)')
      ->from(ProjectExpiringNotification::class, 'n')
      ->where('n.user = :user')
      ->andWhere('n.project = :project')
      ->andWhere('n.created_at >= :since')
      ->setParameter('user', $user)
      ->setParameter('project', $project)
      ->setParameter('since', $since)
    ;

    if ($until instanceof \DateTime) {
      $query->andWhere('n.created_at <= :until')->setParameter('until', $until);
    }

    return (int) $query->getQuery()->getSingleScalarResult() > 0;
  }

  private function addRetention(\DateTime $from, int $tier, float $disk_ratio): \DateTime
  {
    return (clone $from)->modify('+'.$this->applyDiskPressure($tier, $disk_ratio).' days');
  }

  /**
   * Determines which retention tier a project belongs to.
   *
   * @return int days until deletion (-1 = protected/never)
   */
  public function getRetentionTier(Project $project): int
  {
    if (!$project->getVisible()) {
      return self::HIDDEN_DAYS;
    }

    if ($project->isDebugBuild()) {
      return self::DEBUG_DAYS;
    }

    if ($this->isProtected($project)) {
      return self::PROTECTED_DAYS;
    }

    if ($this->isActive($project)) {
      return self::ACTIVE_DAYS;
    }

    return $this->getInactiveTier($project);
  }

  private function getInactiveTier(Project $project): int
  {
    return $this->isStandard($project) ? self::STANDARD_DAYS : self::SHORT_DAYS;
  }

  /**
   * Protected: featured (also as a banner), example, or admin-approved projects. Never deleted.
   */
  public function isProtected(Project $project): bool
  {
    if ($project->isStorageProtected()) {
      return true;
    }

    $projectId = $project->getId();
    if (null === $projectId) {
      return false;
    }

    if (null === $this->protected_project_ids) {
      $this->protected_project_ids = [];
      foreach ([[FeaturedProject::class, 'f.project'], [ExampleProject::class, 'e.project'], [FeaturedBanner::class, 'b.project']] as [$entity, $field]) {
        $ids = $this->entity_manager->createQueryBuilder()
          ->select('IDENTITY('.$field.')')
          ->from($entity, $field[0])
          ->where($field.' IS NOT NULL') // entries whose project is gone
          ->getQuery()
          ->getSingleColumnResult()
        ;
        $this->protected_project_ids += array_fill_keys($ids, true);
      }
    }

    return isset($this->protected_project_ids[$projectId]);
  }

  /**
   * Active: >= 10 downloads OR owner logged in within ACTIVE_DAYS.
   *
   * The login window must not be shorter than the retention it grants: a project would drop to a shorter tier, which
   * counts from the upload, and be deleted at once instead of after the days its owner was shown, without a warning.
   */
  public function isActive(Project $project): bool
  {
    if ($project->getDownloads() >= self::ACTIVE_DOWNLOAD_MINIMUM) {
      return true;
    }

    $user = $project->getUser();
    if (null === $user) {
      return false;
    }

    $lastLogin = $user->getLastLogin();
    if (null === $lastLogin) {
      return false;
    }

    $cutoff = new \DateTime('-'.self::ACTIVE_DAYS.' days');

    return $lastLogin >= $cutoff;
  }

  /**
   * Standard: visible project by a verified user.
   */
  public function isStandard(Project $project): bool
  {
    if (!$project->getVisible()) {
      return false;
    }

    if ($project->getAutoHidden()) {
      return false;
    }

    $user = $project->getUser();
    if (null === $user) {
      return false;
    }

    return $user->isVerified();
  }

  /**
   * Returns the current disk usage ratio for the storage partition (0.0 to 1.0).
   */
  public function getDiskUsageRatio(string $path): float
  {
    $total = @disk_total_space($path);
    $free = @disk_free_space($path);

    if (false === $total || false === $free || 0.0 === $total) {
      return 0.0;
    }

    return 1.0 - ($free / $total);
  }

  /**
   * Applies disk pressure multiplier to retention days.
   */
  public function applyDiskPressure(int $retention_days, float $disk_ratio): int
  {
    if (self::PROTECTED_DAYS === $retention_days) {
      return self::PROTECTED_DAYS;
    }

    if ($disk_ratio >= self::DISK_CRITICAL_THRESHOLD) {
      return (int) ceil($retention_days / 4);
    }

    if ($disk_ratio >= self::DISK_PRESSURE_THRESHOLD) {
      return (int) ceil($retention_days / 2);
    }

    return $retention_days;
  }

  /**
   * Returns true if uploads should be paused due to critical disk pressure.
   */
  public function shouldPauseUploads(float $disk_ratio): bool
  {
    return $disk_ratio >= self::DISK_CRITICAL_THRESHOLD;
  }

  /**
   * Finds and deletes expired projects in batches, except those kept as evidence.
   *
   * @return array{checked: int, deleted: int, errors: int}
   */
  public function deleteExpiredProjects(bool $dry_run = false, string $storage_path = ''): array
  {
    $disk_ratio = '' !== $storage_path ? $this->getDiskUsageRatio($storage_path) : 0.0;

    if ($disk_ratio >= self::DISK_WARN_THRESHOLD) {
      $this->logger->warning('Storage lifecycle: disk usage at {ratio}%', [
        'ratio' => round($disk_ratio * 100.0, 1),
      ]);
    }

    $checked = 0;
    $deleted = 0;
    $errors = 0;
    $offset = 0;
    $now = new \DateTime();
    $lost_files_due_ids = $this->getLostFilesDeletionDueProjectIds($now);

    while (true) {
      $projects = $this->entity_manager->createQueryBuilder()
        ->select('p', 'u') // the tier needs the owner: one query per batch, not one per project
        ->from(Project::class, 'p')
        ->leftJoin('p.user', 'u')
        ->orderBy('p.uploaded_at', \SortDirection::Ascending)
        ->setFirstResult($offset)
        ->setMaxResults(self::BATCH_SIZE)
        ->getQuery()
        ->getResult()
      ;

      if ([] === $projects) {
        break;
      }

      $deleted_in_batch = 0;
      // Asked for every batch: a hold that is set while a long run is going on must count.
      $held_ids = array_flip($this->moderation_actions->findHeldProjectIds());

      /** @var Project $project */
      foreach ($projects as $index => $project) {
        ++$checked;

        // Kept as evidence, also when the owner deleted it. The tier doesn't say so: the owner can see it.
        if (isset($held_ids[$project->getId() ?? ''])) {
          continue;
        }

        $tier = $this->getRetentionTier($project);
        $retention_days = $this->applyDiskPressure($tier, $disk_ratio);

        if (self::PROTECTED_DAYS === $retention_days) {
          continue;
        }

        // Files still lost and the owner was told long enough ago to re-upload: delete regardless of tier.
        // A notice from before the last upload is about an earlier loss and does not count.
        // A lost Scratch import goes at once: opening it on Scratch converts it again.
        // The flag only changes when catrobat:workflow:detect_broken_projects runs, so files restored from a backup
        // since then still count as lost; the disk is the last word, checked only for projects that are due.
        $noticed_at = $lost_files_due_ids[$project->getId() ?? ''] ?? null;
        $lost_files_due = $project->hasMissingFiles()
          && (null !== $project->getScratchId() || (null !== $noticed_at && $noticed_at >= $project->getUploadedAt()))
          && !$this->file_repository->checkIfProjectFilesExist($project->getId() ?? '');
        if (!$lost_files_due) {
          $expiry = $this->getExpiryDate($project, $tier, $disk_ratio);
          if ($expiry >= $now) {
            continue;
          }

          // Overdue: the owner has the warning period first, as promised, also when no earlier run could warn them.
          $owner = $project->getUser();
          if ($owner instanceof User && $this->isOverdue($tier, $expiry, $now)) {
            $since = $this->getOverdueWarningSince($project, $expiry, $now);
            $warned_until = (clone $now)->modify('-'.self::EXPIRY_WARNING_DAYS.' days');
            if (!$this->hasExpiryWarning($project, $owner, $since, $warned_until)) {
              continue;
            }
          }
        }

        $projectId = $project->getId() ?? 'unknown';
        $projectName = $project->getName();

        if ($dry_run) {
          $this->logger->info('Storage lifecycle [DRY-RUN]: would delete project {id} "{name}" (tier: {days}d, uploaded: {uploaded})', [
            'id' => $projectId,
            'name' => $projectName,
            'days' => $retention_days,
            'uploaded' => $project->getUploadedAt()->format('Y-m-d'),
          ]);
          ++$deleted;

          continue;
        }

        try {
          $user = $project->getUser();
          // Only a visible project that moderation did not hide expired from inactivity. An invisible one was deleted
          // by its owner or hidden by an admin, and the lost-files notice already told the owner about the other case.
          if ($user instanceof User && $project->getVisible() && !$project->getAutoHidden() && !$lost_files_due) {
            // Saved with the delete, not before it: a delete that fails must not leave a notice that repeats every run.
            $this->entity_manager->persist(new ProjectDeletedNotification($user, $projectName));
          }
          $this->hardDeleteProject($project);
          ++$deleted;
          ++$deleted_in_batch;
          $this->logger->info('Storage lifecycle: deleted project {id} "{name}"', [
            'id' => $projectId,
            'name' => $projectName,
          ]);
        } catch (\Throwable $e) {
          ++$errors;
          $this->logger->error('Storage lifecycle: failed to delete project {id}: {error}', [
            'id' => $projectId,
            'error' => $e->getMessage(),
            'exception' => $e,
          ]);
          // A failed flush closes the EntityManager and detaches the rest of the batch: start over with a fresh one,
          // past the rows that stay (the ones before this project that were deleted are gone from the query).
          if (!$this->entity_manager->isOpen()) {
            $this->doctrine->resetManager();
            $offset += $index + 1 - $deleted_in_batch;

            continue 2;
          }
        }
      }

      // Deleted rows shift the following ones forward; skipping a full batch would miss them.
      $offset += self::BATCH_SIZE - $deleted_in_batch;
      $this->entity_manager->clear();
    }

    return ['checked' => $checked, 'deleted' => $deleted, 'errors' => $errors];
  }

  /**
   * Projects listed in a lost-files notice that is at least LOST_FILES_GRACE_DAYS old,
   * mapped to the newest such notice's creation time.
   *
   * @return array<string, \DateTimeImmutable>
   */
  private function getLostFilesDeletionDueProjectIds(\DateTimeInterface $now): array
  {
    $cutoff = \DateTimeImmutable::createFromInterface($now)->modify('-'.self::LOST_FILES_GRACE_DAYS.' days');

    return ProjectFilesLostNotification::latestNoticePerProject(
      $this->entity_manager->getRepository(ProjectFilesLostNotification::class)->findAll(),
      $cutoff,
    );
  }

  /**
   * Permanently deletes a project: files, screenshots, thumbnails, and database record.
   * Doctrine cascade handles related entities (comments, notifications, likes, etc.).
   */
  public function hardDeleteProject(Project $project): void
  {
    $projectId = $project->getId();
    if (null === $projectId) {
      throw new \InvalidArgumentException('Cannot hard-delete a project without an ID');
    }

    // The row goes first (flush runs in a transaction): a failed flush must never leave a project without its files.
    $this->entity_manager->remove($project);
    $this->entity_manager->flush();

    // Files whose deletion fails are only orphans: catrobat:clean:extracts and catrobat:clean:compressed sweep those.
    foreach ([
      'zip' => fn () => $this->file_repository->deleteProjectZipFileIfExists($projectId),
      'extract' => fn () => $this->file_repository->deleteProjectExtractFiles($projectId),
      'screenshot' => fn () => $this->screenshot_repository->deleteScreenshot($projectId),
      'thumbnail' => fn () => $this->screenshot_repository->deleteThumbnail($projectId),
    ] as $kind => $delete) {
      try {
        $delete();
      } catch (\Throwable $e) {
        $this->logger->warning('Storage lifecycle: could not delete {kind} files of deleted project {id}: {error}', [
          'kind' => $kind,
          'id' => $projectId,
          'error' => $e->getMessage(),
        ]);
      }
    }
  }

  /**
   * Sends expiry warning notifications for projects that will be deleted within the given threshold.
   *
   * @return array{warned: int}
   */
  public function sendExpiryWarnings(int $warning_days = self::EXPIRY_WARNING_DAYS, string $storage_path = ''): array
  {
    $disk_ratio = '' !== $storage_path ? $this->getDiskUsageRatio($storage_path) : 0.0;
    $now = new \DateTime();
    $warned = 0;
    $offset = 0;

    while (true) {
      $projects = $this->entity_manager->createQueryBuilder()
        ->select('p', 'u') // the tier needs the owner: one query per batch, not one per project
        ->from(Project::class, 'p')
        ->leftJoin('p.user', 'u')
        ->orderBy('p.uploaded_at', \SortDirection::Ascending)
        ->setFirstResult($offset)
        ->setMaxResults(self::BATCH_SIZE)
        ->getQuery()
        ->getResult()
      ;

      if ([] === $projects) {
        break;
      }

      // Asked for every batch, as in deleteExpiredProjects(): nothing is deleted under a hold, so nothing to warn about.
      $held_ids = array_flip($this->moderation_actions->findHeldProjectIds());

      /** @var Project $project */
      foreach ($projects as $project) {
        if (isset($held_ids[$project->getId() ?? ''])) {
          continue;
        }

        $tier = $this->getRetentionTier($project);
        $retention_days = $this->applyDiskPressure($tier, $disk_ratio);

        if (self::PROTECTED_DAYS === $retention_days) {
          continue;
        }

        $expiry = $this->getExpiryDate($project, $tier, $disk_ratio);
        $days_left = (int) $now->diff($expiry)->format('%r%a');

        // Already past the deadline (disk pressure, or a failed delete held it up): warn now, the deletion waits for the warning period.
        $overdue = $this->isOverdue($tier, $expiry, $now);
        if (!$overdue && ($days_left <= 0 || $days_left > $warning_days)) {
          continue;
        }

        $user = $project->getUser();
        if (!$user instanceof User) {
          continue;
        }

        // One warning per deadline. An older one is about a deadline that a login or re-upload has moved since.
        $window_start = $overdue
          ? $this->getOverdueWarningSince($project, $expiry, $now)
          : max((clone $now)->modify('-'.($warning_days + 1).' days'), $project->getUploadedAt());

        if ($this->hasExpiryWarning($project, $user, $window_start)) {
          continue;
        }

        $notification = new ProjectExpiringNotification($user, $project, $overdue ? $warning_days : $days_left);
        $this->entity_manager->persist($notification);
        ++$warned;
      }

      $this->entity_manager->flush();
      $offset += self::BATCH_SIZE;
      $this->entity_manager->clear();
    }

    return ['warned' => $warned];
  }
}
