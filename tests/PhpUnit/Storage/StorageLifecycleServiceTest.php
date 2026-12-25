<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Storage;

use App\DB\Entity\Project\Project;
use App\DB\Entity\User\Notifications\ProjectDeletedNotification;
use App\DB\Entity\User\Notifications\ProjectFilesLostNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Moderation\ContentModerationActionRepository;
use App\Project\CatrobatFile\ProjectFileRepository;
use App\Storage\ScreenshotRepository;
use App\Storage\StorageLifecycleService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** @internal */
#[CoversClass(StorageLifecycleService::class)]
class StorageLifecycleServiceTest extends TestCase
{
  private StorageLifecycleService $service;

  #[\Override]
  protected function setUp(): void
  {
    $this->service = $this->buildServiceWithCounts(0, 0);
  }

  public function testProtectedTierForStorageProtectedProject(): void
  {
    $project = $this->createProjectStub(storageProtected: true);

    self::assertSame(StorageLifecycleService::PROTECTED_DAYS, $this->service->getRetentionTier($project));
    self::assertTrue($this->service->isProtected($project));
  }

  public function testProtectedTierForFeaturedProject(): void
  {
    $service = $this->buildServiceWithCounts(1, 0);

    $project = $this->createProjectStub();

    self::assertTrue($service->isProtected($project));
    self::assertSame(StorageLifecycleService::PROTECTED_DAYS, $service->getRetentionTier($project));
  }

  public function testProtectedTierForExampleProject(): void
  {
    $service = $this->buildServiceWithCounts(0, 1);

    $project = $this->createProjectStub();

    self::assertTrue($service->isProtected($project));
    self::assertSame(StorageLifecycleService::PROTECTED_DAYS, $service->getRetentionTier($project));
  }

  public function testActiveTierHighDownloads(): void
  {
    $project = $this->createProjectStub(downloads: 50, visible: true);

    self::assertTrue($this->service->isActive($project));
    self::assertSame(StorageLifecycleService::ACTIVE_DAYS, $this->service->getRetentionTier($project));
  }

  public function testActiveTierRecentUserLogin(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getLastLogin')->willReturn(new \DateTime('-30 days'));
    $user->method('isVerified')->willReturn(true);

    $project = $this->createProjectStub(downloads: 0, visible: true, user: $user);

    self::assertTrue($this->service->isActive($project));
    self::assertSame(StorageLifecycleService::ACTIVE_DAYS, $this->service->getRetentionTier($project));
  }

  /**
   * The project is years old, so any tier that counts from the upload would be over at once.
   */
  #[DataProvider('provideDaysSinceLogin')]
  public function testRetentionOfAnOldProjectRunsOutDayByDay(int $days_since_login, int $remaining): void
  {
    $user = $this->createStub(User::class);
    $user->method('getLastLogin')->willReturn(new \DateTime('-'.$days_since_login.' days'));
    $user->method('isVerified')->willReturn(true);

    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('old');
    $project->method('getVisible')->willReturn(true);
    $project->method('getUser')->willReturn($user);
    $project->method('getUploadedAt')->willReturn(new \DateTime('-3 years'));

    self::assertSame($remaining, $this->service->getRetentionInfo($project)['remaining']);
  }

  /**
   * @return \Generator<string, array{int, int}>
   */
  public static function provideDaysSinceLogin(): \Generator
  {
    yield 'half a year' => [180, 185];
    yield 'a day later' => [181, 184];
    yield 'when the owner is warned' => [358, 7];
    yield 'the last day' => [364, 1];
    yield 'over' => [366, 0];
  }

  public function testRetentionCountsWholeDays(): void
  {
    $info = [];
    foreach (['00:00:01', '12:34:56', '23:59:59'] as $time) {
      $user = $this->createStub(User::class);
      $user->method('getLastLogin')->willReturn(new \DateTime('-30 days '.$time));
      $user->method('isVerified')->willReturn(true);

      $project = $this->createStub(Project::class);
      $project->method('getVisible')->willReturn(true);
      $project->method('getUser')->willReturn($user);
      $project->method('getUploadedAt')->willReturn(new \DateTime('-3 years'));

      $info[] = $this->service->getRetentionInfo($project);
    }

    self::assertSame('00:00:00', $info[0]['expiry']?->format('H:i:s'));
    self::assertSame(335, $info[0]['remaining']);
    self::assertEquals($info[0], $info[1]);
    self::assertEquals($info[0], $info[2]);
  }

  /** Possible with a session that outlives the login. */
  public function testRetentionOfAProjectUploadedAfterTheLastLoginRunsOutDayByDay(): void
  {
    $remaining = [];
    foreach ([357, 358, 364, 366] as $days_since_login) {
      $user = $this->createStub(User::class);
      $user->method('getLastLogin')->willReturn(new \DateTime('-'.$days_since_login.' days'));
      $user->method('isVerified')->willReturn(true);

      $project = $this->createStub(Project::class);
      $project->method('getId')->willReturn('uploaded later');
      $project->method('getVisible')->willReturn(true);
      $project->method('getUser')->willReturn($user);
      $project->method('getUploadedAt')->willReturn(new \DateTime('-'.($days_since_login - 10).' days'));

      $remaining[$days_since_login] = $this->service->getRetentionInfo($project)['remaining'];
    }

    self::assertSame([357 => 8, 358 => 7, 364 => 1, 366 => 0], $remaining);
  }

  /** The expiry warning tells the owner to upload a new version; the session can be much older than that upload. */
  #[DataProvider('provideDiskRatiosForReUpload')]
  public function testReUploadExtendsAProjectThatOnlyTheLoginKeepsActive(float $disk_ratio, int $days_since_login, int $days_left): void
  {
    $user = $this->createStub(User::class);
    $user->method('getLastLogin')->willReturn(new \DateTime('-'.$days_since_login.' days'));
    $user->method('isVerified')->willReturn(true);

    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('re-uploaded');
    $project->method('getVisible')->willReturn(true);
    $project->method('getUser')->willReturn($user);
    $project->method('getUploadedAt')->willReturn(new \DateTime('today'));

    $expiry = $this->service->getExpiryDate($project, $this->service->getRetentionTier($project), $disk_ratio);

    self::assertSame(new \DateTime('+'.$days_left.' days')->format('Y-m-d'), $expiry->format('Y-m-d'));
  }

  /** @return \Generator<string, array{float, int, int}> */
  public static function provideDiskRatiosForReUpload(): \Generator
  {
    yield 'normal' => [0.5, 360, 90];
    yield 'disk pressure' => [0.87, 180, 45];
    yield 'critical' => [0.96, 90, 23];
    yield 'the login still gives more' => [0.5, 100, 265];
  }

  public function testStandardTierVisibleVerifiedUser(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getLastLogin')->willReturn(new \DateTime('-400 days'));
    $user->method('isVerified')->willReturn(true);

    $project = $this->createProjectStub(downloads: 5, visible: true, autoHidden: false, user: $user);

    self::assertTrue($this->service->isStandard($project));
    self::assertSame(StorageLifecycleService::STANDARD_DAYS, $this->service->getRetentionTier($project));
  }

  public function testShortTierZeroDownloadsInactiveUser(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getLastLogin')->willReturn(new \DateTime('-365 days'));
    $user->method('isVerified')->willReturn(false);

    $project = $this->createProjectStub(downloads: 0, visible: true, autoHidden: false, user: $user);

    self::assertFalse($this->service->isActive($project));
    self::assertFalse($this->service->isStandard($project));
    self::assertSame(StorageLifecycleService::SHORT_DAYS, $this->service->getRetentionTier($project));
  }

  public function testDebugTierForDebugBuild(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getLastLogin')->willReturn(new \DateTime('-365 days'));
    $user->method('isVerified')->willReturn(false);

    $project = $this->createProjectStub(downloads: 0, visible: true, autoHidden: false, debugBuild: true, user: $user);

    self::assertSame(StorageLifecycleService::DEBUG_DAYS, $this->service->getRetentionTier($project));
  }

  public function testHiddenProjectReturnsZeroDays(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getLastLogin')->willReturn(new \DateTime('-400 days'));
    $user->method('isVerified')->willReturn(true);

    $project = $this->createProjectStub(downloads: 5, visible: false, user: $user);

    self::assertSame(StorageLifecycleService::HIDDEN_DAYS, $this->service->getRetentionTier($project));
  }

  public function testShortTierForAutoHiddenProject(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getLastLogin')->willReturn(new \DateTime('-400 days'));
    $user->method('isVerified')->willReturn(true);

    $project = $this->createProjectStub(downloads: 5, visible: true, autoHidden: true, user: $user);

    self::assertFalse($this->service->isStandard($project));
    self::assertSame(StorageLifecycleService::SHORT_DAYS, $this->service->getRetentionTier($project));
  }

  public function testShortTierForUnverifiedUser(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getLastLogin')->willReturn(new \DateTime('-400 days'));
    $user->method('isVerified')->willReturn(false);

    $project = $this->createProjectStub(downloads: 5, visible: true, autoHidden: false, user: $user);

    self::assertFalse($this->service->isStandard($project));
    self::assertSame(StorageLifecycleService::SHORT_DAYS, $this->service->getRetentionTier($project));
  }

  public function testDiskPressureHalvesRetention(): void
  {
    $result = $this->service->applyDiskPressure(90, 0.87);
    self::assertSame(45, $result);
  }

  public function testDiskCriticalQuartersRetention(): void
  {
    $result = $this->service->applyDiskPressure(90, 0.96);
    self::assertSame(23, $result);
  }

  public function testDiskPressureDoesNotAffectProtected(): void
  {
    $result = $this->service->applyDiskPressure(StorageLifecycleService::PROTECTED_DAYS, 0.99);
    self::assertSame(StorageLifecycleService::PROTECTED_DAYS, $result);
  }

  public function testNormalDiskDoesNotChangeRetention(): void
  {
    $result = $this->service->applyDiskPressure(90, 0.50);
    self::assertSame(90, $result);
  }

  public function testShouldPauseUploadsAtCritical(): void
  {
    self::assertTrue($this->service->shouldPauseUploads(0.96));
    self::assertFalse($this->service->shouldPauseUploads(0.94));
    self::assertFalse($this->service->shouldPauseUploads(0.50));
  }

  public function testDeletesEveryExpiredProjectAcrossBatches(): void
  {
    $table = [];
    for ($i = 0; $i < 150; ++$i) {
      $table[] = $this->createProjectStub();
    }

    $result = $this->buildServiceOverTable($table, flushFails: false)->deleteExpiredProjects();

    self::assertSame(['checked' => 150, 'deleted' => 150, 'errors' => 0], $result);
    self::assertSame([], $table);
  }

  public function testStopsOnceTheEntityManagerIsClosed(): void
  {
    $table = [$this->createProjectStub(), $this->createProjectStub()];

    $result = $this->buildServiceOverTable($table, flushFails: true)->deleteExpiredProjects();

    self::assertSame(['checked' => 1, 'deleted' => 0, 'errors' => 1], $result);
  }

  public function testNotifiesTheOwnerWhenAVisibleProjectExpires(): void
  {
    $table = [$this->createProjectStub()];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, flushFails: false, persisted: $persisted)->deleteExpiredProjects();

    self::assertSame(1, $result['deleted']);
    self::assertCount(1, $persisted);
    self::assertInstanceOf(ProjectDeletedNotification::class, $persisted[0]);
  }

  public function testDoesNotNotifyTheOwnerOfAnInvisibleProject(): void
  {
    // Deleted by the owner or hidden by an admin: "removed due to inactivity" would be wrong.
    $table = [$this->createProjectStub(visible: false)];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, flushFails: false, persisted: $persisted)->deleteExpiredProjects();

    self::assertSame(1, $result['deleted']);
    self::assertSame([], $table);
    self::assertSame([], $persisted);
  }

  public function testDoesNotNotifyTheOwnerOfAProjectHiddenByModeration(): void
  {
    // Still visible, but hidden by moderation: the notice invites the owner to upload the rejected content again.
    $table = [$this->createProjectStub(autoHidden: true)];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, flushFails: false, persisted: $persisted)->deleteExpiredProjects();

    self::assertSame(1, $result['deleted']);
    self::assertSame([], $table);
    self::assertSame([], $persisted);
  }

  public function testDoesNotNotifyTheOwnerWhenTheDeletionFails(): void
  {
    $table = [$this->createProjectStub()];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, flushFails: true, persisted: $persisted)->deleteExpiredProjects();

    self::assertSame(['checked' => 1, 'deleted' => 0, 'errors' => 1], $result);
    self::assertSame([], $persisted);
  }

  public function testDeletesProjectWithLostFilesFifteenDaysAfterTheNotice(): void
  {
    $table = [$this->createLostFilesProjectStub('lost', hasMissingFiles: true)];

    $result = $this->buildServiceOverTable($table, flushFails: false, notices: [$this->createNotice('lost', '-15 days')])->deleteExpiredProjects();

    self::assertSame(1, $result['deleted']);
    self::assertSame([], $table);
  }

  public function testKeepsProjectWithLostFilesThirteenDaysAfterTheNotice(): void
  {
    $table = [$this->createLostFilesProjectStub('lost', hasMissingFiles: true)];

    $result = $this->buildServiceOverTable($table, flushFails: false, notices: [$this->createNotice('lost', '-13 days')])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testKeepsRestoredProjectAfterTheNotice(): void
  {
    $table = [$this->createLostFilesProjectStub('restored', hasMissingFiles: false)];

    $result = $this->buildServiceOverTable($table, flushFails: false, notices: [$this->createNotice('restored', '-15 days')])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testKeepsProjectLostAgainAfterARestoreUntilItIsNoticedAgain(): void
  {
    // Notified 20 days ago, re-uploaded 5 days ago, flagged again since: the old notice is about the earlier loss.
    $table = [$this->createLostFilesProjectStub('lost', hasMissingFiles: true, uploadedAt: '-5 days')];

    $result = $this->buildServiceOverTable($table, flushFails: false, notices: [$this->createNotice('lost', '-20 days')])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testKeepsProjectWithLostFilesWhoseOwnerWasNeverNotified(): void
  {
    $table = [$this->createLostFilesProjectStub('lost', hasMissingFiles: true)];

    $result = $this->buildServiceOverTable($table, flushFails: false, notices: [$this->createNotice('other', '-15 days')])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testDeletesLostScratchImportWithoutWaitingForANotice(): void
  {
    $table = [$this->createLostFilesProjectStub('lost', hasMissingFiles: true, scratchId: 123)];

    $result = $this->buildServiceOverTable($table, flushFails: false)->deleteExpiredProjects();

    self::assertSame(1, $result['deleted']);
    self::assertSame([], $table);
  }

  public function testKeepsFlaggedProjectWhoseFilesWereRestoredSinceTheNotice(): void
  {
    // Restored from a backup: the flag stays until catrobat:workflow:detect_broken_projects clears it.
    $table = [$this->createLostFilesProjectStub('restored', hasMissingFiles: true)];

    $result = $this->buildServiceOverTable($table, flushFails: false, notices: [$this->createNotice('restored', '-15 days')], restoredIds: ['restored'])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testKeepsFlaggedScratchImportWhoseFilesWereRestored(): void
  {
    $table = [$this->createLostFilesProjectStub('restored', hasMissingFiles: true, scratchId: 123)];

    $result = $this->buildServiceOverTable($table, flushFails: false, restoredIds: ['restored'])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testKeepsIntactScratchImport(): void
  {
    $table = [$this->createLostFilesProjectStub('intact', hasMissingFiles: false, scratchId: 123)];

    $result = $this->buildServiceOverTable($table, flushFails: false)->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testGetRetentionInfoReturnsRealExpiryDateForOlderProject(): void
  {
    $table = [];
    $service = $this->buildServiceOverTable($table, false);

    $uploaded_at = new \DateTime('-45 days');
    $user = $this->createStub(User::class);
    $user->method('isVerified')->willReturn(true);

    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('older-project');
    $project->method('getVisible')->willReturn(true);
    $project->method('getDownloads')->willReturn(0);
    $project->method('getUser')->willReturn($user);
    $project->method('getUploadedAt')->willReturn($uploaded_at);

    $info = $service->getRetentionInfo($project);
    $expected_expiry = $service->getExpiryDate($project, $info['tier'])->setTime(0, 0);

    self::assertSame(StorageLifecycleService::STANDARD_DAYS, $info['tier']);
    self::assertEquals($expected_expiry, $info['expiry']);
    self::assertSame(45, $info['remaining']);
  }

  /**
   * An active project that normal retention keeps for a year.
   */
  private function createLostFilesProjectStub(string $id, bool $hasMissingFiles, string $uploadedAt = '-30 days', ?int $scratchId = null): Project
  {
    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn($id);
    $project->method('getScratchId')->willReturn($scratchId);
    $project->method('hasMissingFiles')->willReturn($hasMissingFiles);
    $project->method('getDownloads')->willReturn(100);
    $project->method('getVisible')->willReturn(true);
    $project->method('getUser')->willReturn($this->createStub(User::class));
    $project->method('getUploadedAt')->willReturn(new \DateTime($uploadedAt));
    $project->method('getName')->willReturn('Lost Project');

    return $project;
  }

  private function createNotice(string $projectId, string $age): ProjectFilesLostNotification
  {
    $notice = new ProjectFilesLostNotification($this->createStub(User::class), [$projectId => 'Lost Project']);
    $notice->setCreatedAt(new \DateTime($age));

    return $notice;
  }

  /**
   * @param list<Project>                      $table       rows; removed projects are dropped from it on flush
   * @param list<ProjectFilesLostNotification> $notices
   * @param list<string>                       $restoredIds ids whose zip or extracted code.xml is on disk again
   * @param list<object>                       $persisted   receives every entity the service persists
   */
  private function buildServiceOverTable(array &$table, bool $flushFails, array $notices = [], array $restoredIds = [], array &$persisted = []): StorageLifecycleService
  {
    $offset = 0;
    $removed = null;
    $open = true;

    $query = $this->createStub(Query::class);
    $query->method('getSingleColumnResult')->willReturn([]);
    $query->method('getResult')->willReturnCallback(static function () use (&$table, &$offset): array {
      return array_slice($table, $offset, 100);
    });

    $qb = $this->createStub(QueryBuilder::class);
    foreach (['select', 'from', 'where', 'setParameter', 'leftJoin', 'orderBy', 'setMaxResults'] as $method) {
      $qb->method($method)->willReturnSelf();
    }
    $qb->method('setFirstResult')->willReturnCallback(static function (int $first) use (&$offset, $qb): QueryBuilder {
      $offset = $first;

      return $qb;
    });
    $qb->method('getQuery')->willReturn($query);

    $notice_repository = $this->createStub(EntityRepository::class);
    $notice_repository->method('findAll')->willReturn($notices);

    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('createQueryBuilder')->willReturn($qb);
    $em->method('getRepository')->willReturn($notice_repository);
    $em->method('isOpen')->willReturnCallback(static function () use (&$open): bool {
      return $open;
    });
    $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
      $persisted[] = $entity;
    });
    $em->method('remove')->willReturnCallback(static function (object $project) use (&$removed): void {
      $removed = $project;
    });
    $em->method('flush')->willReturnCallback(static function () use (&$table, &$removed, &$open, $flushFails): void {
      if (null === $removed) {
        return;
      }
      if ($flushFails) {
        $open = false;

        throw new \RuntimeException('foreign key constraint fails');
      }
      $table = array_values(array_filter($table, static fn (Project $p): bool => $p !== $removed));
      $removed = null;
    });

    $file_repository = $this->createStub(ProjectFileRepository::class);
    $file_repository->method('checkIfProjectFilesExist')->willReturnCallback(
      static fn (string $id): bool => in_array($id, $restoredIds, true)
    );

    return new StorageLifecycleService(
      $em,
      $file_repository,
      $this->createStub(ScreenshotRepository::class),
      new NullLogger(),
      $this->createStub(ContentModerationActionRepository::class),
    );
  }

  private function createProjectStub(
    bool $storageProtected = false,
    int $downloads = 0,
    bool $visible = true,
    bool $autoHidden = false,
    bool $debugBuild = false,
    ?User $user = null,
  ): Project {
    if (null === $user) {
      $user = $this->createStub(User::class);
      $user->method('getLastLogin')->willReturn(null);
      $user->method('isVerified')->willReturn(false);
    }

    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('test-project-id');
    $project->method('isStorageProtected')->willReturn($storageProtected);
    $project->method('getDownloads')->willReturn($downloads);
    $project->method('getVisible')->willReturn($visible);
    $project->method('getAutoHidden')->willReturn($autoHidden);
    $project->method('isDebugBuild')->willReturn($debugBuild);
    $project->method('getUser')->willReturn($user);
    $project->method('getUploadedAt')->willReturn(new \DateTime('-400 days'));
    $project->method('getName')->willReturn('Test Project');

    return $project;
  }

  private function buildServiceWithCounts(int $featured, int $example): StorageLifecycleService
  {
    $query = $this->createStub(Query::class);

    $callCount = 0;
    $query->method('getSingleColumnResult')
      ->willReturnCallback(function () use (&$callCount, $featured, $example): array {
        $count = 0 === $callCount++ % 2 ? $featured : $example;

        return $count > 0 ? ['test-project-id'] : [];
      })
    ;

    $qb = $this->createStub(QueryBuilder::class);
    $qb->method('select')->willReturnSelf();
    $qb->method('from')->willReturnSelf();
    $qb->method('where')->willReturnSelf();
    $qb->method('setParameter')->willReturnSelf();
    $qb->method('getQuery')->willReturn($query);

    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('createQueryBuilder')->willReturn($qb);

    return new StorageLifecycleService(
      $em,
      $this->createStub(ProjectFileRepository::class),
      $this->createStub(ScreenshotRepository::class),
      new NullLogger(),
      $this->createStub(ContentModerationActionRepository::class),
    );
  }
}
