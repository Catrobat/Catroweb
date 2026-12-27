<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Storage;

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
use App\Storage\ScreenshotRepository;
use App\Storage\StorageLifecycleService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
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

  public function testProtectedTierForProjectWithAFeaturedBanner(): void
  {
    $service = $this->buildServiceWithCounts(0, 0, 1);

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

    $result = $this->buildServiceOverTable($table, warnings: [new \DateTime('-8 days')])->deleteExpiredProjects();

    self::assertSame(['checked' => 150, 'deleted' => 150, 'errors' => 0], $result);
    self::assertSame([], $table);
  }

  public function testGoesOnWithTheNextProjectAfterAFailedDelete(): void
  {
    $table = [$this->createProjectStub(), $this->createProjectStub()];
    $failing = $table[0];

    $result = $this->buildServiceOverTable($table, $failing, warnings: [new \DateTime('-8 days')])->deleteExpiredProjects();

    self::assertSame(['checked' => 2, 'deleted' => 1, 'errors' => 1], $result);
    self::assertSame([$failing], $table);
  }

  public function testResumesAtTheRightRowWhenAFailureHitsTheMiddleOfABatch(): void
  {
    $table = [];
    for ($i = 0; $i < 250; ++$i) {
      $table[] = $this->createProjectStub();
    }
    $failing = $table[50];

    $result = $this->buildServiceOverTable($table, $failing, warnings: [new \DateTime('-8 days')])->deleteExpiredProjects();

    self::assertSame(['checked' => 250, 'deleted' => 249, 'errors' => 1], $result);
    self::assertSame([$failing], $table);
  }

  public function testNotifiesTheOwnerWhenAVisibleProjectExpires(): void
  {
    $table = [$this->createProjectStub()];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, warnings: [new \DateTime('-8 days')], persisted: $persisted)->deleteExpiredProjects();

    self::assertSame(1, $result['deleted']);
    self::assertCount(1, $persisted);
    self::assertInstanceOf(ProjectDeletedNotification::class, $persisted[0]);
  }

  public function testDoesNotNotifyTheOwnerOfAnInvisibleProject(): void
  {
    // Deleted by the owner or hidden by an admin: "removed due to inactivity" would be wrong.
    $table = [$this->createProjectStub(visible: false)];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, persisted: $persisted)->deleteExpiredProjects();

    self::assertSame(1, $result['deleted']);
    self::assertSame([], $table);
    self::assertSame([], $persisted);
  }

  public function testDoesNotNotifyTheOwnerOfAProjectHiddenByModeration(): void
  {
    // Still visible, but hidden by moderation: the notice invites the owner to upload the rejected content again.
    $table = [$this->createProjectStub(autoHidden: true)];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, warnings: [new \DateTime('-8 days')], persisted: $persisted)->deleteExpiredProjects();

    self::assertSame(1, $result['deleted']);
    self::assertSame([], $table);
    self::assertSame([], $persisted);
  }

  public function testDoesNotNotifyTheOwnerWhenTheDeletionFails(): void
  {
    $project = $this->createProjectStub();
    $table = [$project];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, $project, warnings: [new \DateTime('-8 days')], persisted: $persisted)->deleteExpiredProjects();

    // The notice is saved with the delete: both fail together, nothing is left that every run would repeat.
    self::assertSame(['checked' => 1, 'deleted' => 0, 'errors' => 1], $result);
    self::assertSame([$project], $table);
  }

  public function testDeletesProjectWithLostFilesFifteenDaysAfterTheNotice(): void
  {
    $table = [$this->createLostFilesProjectStub('lost', hasMissingFiles: true)];

    $result = $this->buildServiceOverTable($table, notices: [$this->createNotice('lost', '-15 days')])->deleteExpiredProjects();

    self::assertSame(1, $result['deleted']);
    self::assertSame([], $table);
  }

  public function testKeepsProjectWithLostFilesThirteenDaysAfterTheNotice(): void
  {
    $table = [$this->createLostFilesProjectStub('lost', hasMissingFiles: true)];

    $result = $this->buildServiceOverTable($table, notices: [$this->createNotice('lost', '-13 days')])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testKeepsRestoredProjectAfterTheNotice(): void
  {
    $table = [$this->createLostFilesProjectStub('restored', hasMissingFiles: false)];

    $result = $this->buildServiceOverTable($table, notices: [$this->createNotice('restored', '-15 days')])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testKeepsProjectLostAgainAfterARestoreUntilItIsNoticedAgain(): void
  {
    // Notified 20 days ago, re-uploaded 5 days ago, flagged again since: the old notice is about the earlier loss.
    $table = [$this->createLostFilesProjectStub('lost', hasMissingFiles: true, uploadedAt: '-5 days')];

    $result = $this->buildServiceOverTable($table, notices: [$this->createNotice('lost', '-20 days')])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testKeepsProjectWithLostFilesWhoseOwnerWasNeverNotified(): void
  {
    $table = [$this->createLostFilesProjectStub('lost', hasMissingFiles: true)];

    $result = $this->buildServiceOverTable($table, notices: [$this->createNotice('other', '-15 days')])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testDeletesLostScratchImportWithoutWaitingForANotice(): void
  {
    $table = [$this->createLostFilesProjectStub('lost', hasMissingFiles: true, scratchId: 123)];

    $result = $this->buildServiceOverTable($table)->deleteExpiredProjects();

    self::assertSame(1, $result['deleted']);
    self::assertSame([], $table);
  }

  public function testKeepsFlaggedProjectWhoseFilesWereRestoredSinceTheNotice(): void
  {
    // Restored from a backup: the flag stays until catrobat:workflow:detect_broken_projects clears it.
    $table = [$this->createLostFilesProjectStub('restored', hasMissingFiles: true)];

    $result = $this->buildServiceOverTable($table, notices: [$this->createNotice('restored', '-15 days')], restoredIds: ['restored'])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testKeepsFlaggedScratchImportWhoseFilesWereRestored(): void
  {
    $table = [$this->createLostFilesProjectStub('restored', hasMissingFiles: true, scratchId: 123)];

    $result = $this->buildServiceOverTable($table, restoredIds: ['restored'])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testKeepsIntactScratchImport(): void
  {
    $table = [$this->createLostFilesProjectStub('intact', hasMissingFiles: false, scratchId: 123)];

    $result = $this->buildServiceOverTable($table)->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testGetRetentionInfoReturnsRealExpiryDateForOlderProject(): void
  {
    $table = [];
    $service = $this->buildServiceOverTable($table);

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

  /** An active project its owner logged in to 200 days ago: 165 days left, but the deadline is 17 days ago at 85%. */
  public function testRetentionInfoReflectsDiskPressure(): void
  {
    $table = [];

    self::assertSame(165, $this->buildServiceOverTable($table)->getRetentionInfo($this->createPressuredProjectStub())['remaining']);
    self::assertSame(0, $this->buildServiceOverTable($table, disk_ratio: 0.86)->getRetentionInfo($this->createPressuredProjectStub())['remaining']);
  }

  public function testKeepsProjectThatDiskPressureMadeOverdueUntilTheOwnerIsWarned(): void
  {
    $table = [$this->createPressuredProjectStub()];

    $result = $this->buildServiceOverTable($table, disk_ratio: 0.86)->deleteExpiredProjects(false, '/storage');

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testKeepsProjectThatDiskPressureMadeOverdueWhileTheWarningIsYoungerThanAWeek(): void
  {
    $table = [$this->createPressuredProjectStub()];

    $result = $this->buildServiceOverTable($table, disk_ratio: 0.86, warnings: [new \DateTime('-6 days')])->deleteExpiredProjects(false, '/storage');

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testDeletesProjectThatDiskPressureMadeOverdueOnceTheWarningIsAWeekOld(): void
  {
    $table = [$this->createPressuredProjectStub()];

    $result = $this->buildServiceOverTable($table, disk_ratio: 0.86, warnings: [new \DateTime('-8 days')])->deleteExpiredProjects(false, '/storage');

    self::assertSame(1, $result['deleted']);
    self::assertSame([], $table);
  }

  /** A warning from before the window of this deadline is about a deadline that a login has moved. */
  public function testIgnoresWarningThatIsOlderThanTheDeadlineItIsAbout(): void
  {
    $table = [$this->createPressuredProjectStub()];

    $result = $this->buildServiceOverTable($table, disk_ratio: 0.86, warnings: [new \DateTime('-300 days')])->deleteExpiredProjects(false, '/storage');

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  /** The pressure went and came back: the owner is warned again instead of losing the project to an old warning. */
  public function testIgnoresWarningThatIsOlderThanTwoWeeks(): void
  {
    $table = [$this->createPressuredProjectStub()];

    $result = $this->buildServiceOverTable($table, disk_ratio: 0.86, warnings: [new \DateTime('-15 days')])->deleteExpiredProjects(false, '/storage');

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testWarnsAgainWhenTheWarningIsOlderThanTwoWeeks(): void
  {
    $table = [$this->createPressuredProjectStub()];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, disk_ratio: 0.86, warnings: [new \DateTime('-15 days')], persisted: $persisted)->sendExpiryWarnings(7, '/storage');

    self::assertSame(['warned' => 1], $result);
  }

  /** It waited behind a project that failed to delete: no earlier run could warn its owner. */
  public function testKeepsAProjectThatIsOverdueWithoutDiskPressureUntilTheOwnerIsWarned(): void
  {
    $table = [$this->createPressuredProjectStub(loginDaysAgo: 400)];

    $result = $this->buildServiceOverTable($table)->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testKeepsAProjectThatIsOverdueWithoutDiskPressureWhileTheWarningIsYoungerThanAWeek(): void
  {
    $table = [$this->createPressuredProjectStub(loginDaysAgo: 400)];

    $result = $this->buildServiceOverTable($table, warnings: [new \DateTime('-6 days')])->deleteExpiredProjects();

    self::assertSame(0, $result['deleted']);
    self::assertCount(1, $table);
  }

  public function testDeletesAProjectThatIsOverdueWithoutDiskPressureOnceTheWarningIsAWeekOld(): void
  {
    $table = [$this->createPressuredProjectStub(loginDaysAgo: 400)];

    $result = $this->buildServiceOverTable($table, warnings: [new \DateTime('-8 days')])->deleteExpiredProjects();

    self::assertSame(1, $result['deleted']);
    self::assertSame([], $table);
  }

  /** A hidden project is not shown to anyone: no warning to wait for. */
  public function testDeletesAHiddenProjectWithoutAWarning(): void
  {
    $table = [$this->createProjectStub(visible: false)];

    $result = $this->buildServiceOverTable($table)->deleteExpiredProjects();

    self::assertSame(1, $result['deleted']);
    self::assertSame([], $table);
  }

  public function testWarnsOwnerWhenDiskPressureMakesProjectOverdue(): void
  {
    $table = [$this->createPressuredProjectStub()];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, disk_ratio: 0.86, persisted: $persisted)->sendExpiryWarnings(7, '/storage');

    self::assertSame(['warned' => 1], $result);
    self::assertCount(1, $persisted);
    self::assertInstanceOf(ProjectExpiringNotification::class, $persisted[0]);
    self::assertSame(StorageLifecycleService::EXPIRY_WARNING_DAYS, $persisted[0]->getExpiryDays());
  }

  public function testWarnsOnlyOnceWhenDiskPressureMakesProjectOverdue(): void
  {
    $table = [$this->createPressuredProjectStub()];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, disk_ratio: 0.86, warnings: [new \DateTime('-10 days')], persisted: $persisted)->sendExpiryWarnings(7, '/storage');

    self::assertSame(['warned' => 0], $result);
    self::assertSame([], $persisted);
  }

  public function testWarnsOwnerOfAProjectThatIsOverdueWithoutDiskPressureAndNeverWarned(): void
  {
    $table = [$this->createPressuredProjectStub(loginDaysAgo: 400)];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, persisted: $persisted)->sendExpiryWarnings();

    self::assertSame(['warned' => 1], $result);
    self::assertCount(1, $persisted);
    self::assertInstanceOf(ProjectExpiringNotification::class, $persisted[0]);
    self::assertSame(StorageLifecycleService::EXPIRY_WARNING_DAYS, $persisted[0]->getExpiryDays());
  }

  /** Nothing is deleted under a hold: a warning every two weeks would be about nothing. */
  public function testDoesNotWarnTheOwnerOfAProjectKeptAsEvidence(): void
  {
    $table = [$this->createPressuredProjectStub(loginDaysAgo: 400)];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, persisted: $persisted, held_ids: ['pressured'])->sendExpiryWarnings();

    self::assertSame(['warned' => 0], $result);
    self::assertSame([], $persisted);
  }

  public function testDoesNotWarnTheOwnerOfAnOverdueProjectTwice(): void
  {
    $table = [$this->createPressuredProjectStub(loginDaysAgo: 400)];
    $persisted = [];

    $result = $this->buildServiceOverTable($table, warnings: [new \DateTime('-3 days')], persisted: $persisted)->sendExpiryWarnings();

    self::assertSame(['warned' => 0], $result);
    self::assertSame([], $persisted);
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

  /** Kept active by its owner's login alone: 365 days after it, 183 under disk pressure. */
  private function createPressuredProjectStub(int $loginDaysAgo = 200): Project
  {
    $user = $this->createStub(User::class);
    $user->method('getLastLogin')->willReturn(new \DateTime('-'.$loginDaysAgo.' days'));
    $user->method('isVerified')->willReturn(true);

    $project = $this->createStub(Project::class);
    $project->method('getId')->willReturn('pressured');
    $project->method('getVisible')->willReturn(true);
    $project->method('getUser')->willReturn($user);
    $project->method('getUploadedAt')->willReturn(new \DateTime('-3 years'));
    $project->method('getName')->willReturn('Pressured Project');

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
   * @param Project|null                       $failing     the project whose delete fails and closes the entity manager
   * @param list<ProjectFilesLostNotification> $notices
   * @param list<string>                       $restoredIds ids whose zip or extracted code.xml is on disk again
   * @param list<\DateTime>                    $warnings    when the owner got an expiry warning for the project
   * @param list<object>                       $persisted
   * @param list<string>                       $held_ids    projects kept as evidence
   */
  private function buildServiceOverTable(array &$table, ?Project $failing = null, array $notices = [], array $restoredIds = [], float $disk_ratio = 0.0, array $warnings = [], array &$persisted = [], array $held_ids = []): StorageLifecycleService
  {
    $offset = 0;
    $removed = null;
    $open = true;

    $query = $this->createStub(Query::class);
    $query->method('getSingleColumnResult')->willReturn([]);
    $query->method('getResult')->willReturnCallback(static function () use (&$table, &$offset): array {
      return array_slice($table, $offset, 100);
    });

    /** @var array<string, \DateTime> $params */
    $params = [];
    $query->method('getSingleScalarResult')->willReturnCallback(static function () use (&$params, $warnings): int {
      return count(array_filter($warnings, static fn (\DateTime $at): bool => $at >= $params['since'] && $at <= ($params['until'] ?? new \DateTime('+1 day'))));
    });

    $qb = $this->createStub(QueryBuilder::class);
    foreach (['from', 'where', 'andWhere', 'leftJoin', 'orderBy', 'setMaxResults'] as $method) {
      $qb->method($method)->willReturnSelf();
    }
    // Every query starts with select: forget the parameters of the one before.
    $qb->method('select')->willReturnCallback(static function () use (&$params, $qb): QueryBuilder {
      $params = [];

      return $qb;
    });
    $qb->method('setParameter')->willReturnCallback(static function (string $name, mixed $value) use (&$params, $qb): QueryBuilder {
      $params[$name] = $value;

      return $qb;
    });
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
    $em->method('flush')->willReturnCallback(static function () use (&$table, &$removed, &$open, &$persisted, $failing): void {
      if (null === $removed) {
        // The notice goes in the same flush as the delete: a flush of its own would repeat it after a failed delete.
        if ([] !== array_filter($persisted, static fn (object $entity): bool => $entity instanceof ProjectDeletedNotification)) {
          throw new \LogicException('the deleted notice was flushed without a project to delete');
        }

        return;
      }
      if ($removed === $failing) {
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

    $doctrine = $this->createStub(ManagerRegistry::class);
    $doctrine->method('resetManager')->willReturnCallback(function () use (&$open, &$removed): ObjectManager {
      $open = true; // a fresh manager
      $removed = null;

      return $this->createStub(ObjectManager::class);
    });

    $moderation_actions = $this->createStub(ContentModerationActionRepository::class);
    $moderation_actions->method('findHeldProjectIds')->willReturn($held_ids);

    return new class($em, $file_repository, $this->createStub(ScreenshotRepository::class), new NullLogger(), $moderation_actions, $doctrine, $disk_ratio) extends StorageLifecycleService {
      public function __construct(
        EntityManagerInterface $em,
        ProjectFileRepository $file_repository,
        ScreenshotRepository $screenshot_repository,
        LoggerInterface $logger,
        ContentModerationActionRepository $moderation_actions,
        ManagerRegistry $doctrine,
        private readonly float $disk_ratio,
      ) {
        parent::__construct($em, $file_repository, $screenshot_repository, $logger, $moderation_actions, $doctrine, '/storage');
      }

      #[\Override]
      public function getDiskUsageRatio(string $path): float
      {
        return $this->disk_ratio;
      }
    };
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

  private function buildServiceWithCounts(int $featured, int $example, int $banner = 0): StorageLifecycleService
  {
    $counts = [FeaturedProject::class => $featured, ExampleProject::class => $example, FeaturedBanner::class => $banner];
    $queried = new \ArrayObject(); // the entity the query being built selects from

    $query = $this->createStub(Query::class);
    $query->method('getSingleColumnResult')
      ->willReturnCallback(static function () use ($queried, $counts): array {
        return ($counts[$queried['entity'] ?? ''] ?? 0) > 0 ? ['test-project-id'] : [];
      })
    ;

    $qb = $this->createStub(QueryBuilder::class);
    $qb->method('select')->willReturnSelf();
    $qb->method('from')->willReturnCallback(static function (string $from) use ($queried, $qb): QueryBuilder {
      $queried['entity'] = $from;

      return $qb;
    });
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
      $this->createStub(ManagerRegistry::class),
    );
  }
}
