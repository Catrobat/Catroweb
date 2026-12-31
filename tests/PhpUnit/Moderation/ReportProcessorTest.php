<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Moderation;

use App\DB\Entity\Moderation\ContentModerationAction;
use App\DB\Entity\Moderation\ContentReport;
use App\DB\Entity\Project\Project;
use App\DB\Entity\User\Notifications\ModerationNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Moderation\ContentModerationActionRepository;
use App\DB\EntityRepository\Moderation\ContentReportRepository;
use App\DB\Enum\ContentType;
use App\DB\Enum\ReportState;
use App\Moderation\AutoModerationService;
use App\Moderation\ContentVisibilityManager;
use App\Moderation\ReportException;
use App\Moderation\ReportProcessor;
use App\Moderation\TrustScoreCalculator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * @internal
 */
#[CoversClass(ReportProcessor::class)]
final class ReportProcessorTest extends TestCase
{
  private function buildProcessor(
    ?ContentReportRepository $report_repository = null,
    ?TrustScoreCalculator $trust_calculator = null,
    ?AutoModerationService $auto_moderation = null,
    ?ContentVisibilityManager $visibility_manager = null,
    ?EntityManagerInterface $entity_manager = null,
    ?RateLimiterFactoryInterface $burst_limiter = null,
    ?RateLimiterFactoryInterface $daily_limiter = null,
    ?ContentModerationActionRepository $action_repository = null,
  ): ReportProcessor {
    return new ReportProcessor(
      $report_repository ?? $this->createStub(ContentReportRepository::class),
      $action_repository ?? $this->createStub(ContentModerationActionRepository::class),
      $trust_calculator ?? $this->createStub(TrustScoreCalculator::class),
      $auto_moderation ?? $this->createStub(AutoModerationService::class),
      $visibility_manager ?? $this->createStub(ContentVisibilityManager::class),
      $entity_manager ?? $this->createStub(EntityManagerInterface::class),
      $burst_limiter ?? $this->createAcceptingLimiterFactory(),
      $daily_limiter ?? $this->createAcceptingLimiterFactory(),
    );
  }

  private function createUserStub(string $id = 'reporter-id', bool $verified = true, array $roles = []): User
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn($id);
    $user->method('isVerified')->willReturn($verified);
    $user->method('hasRole')->willReturnCallback(fn (string $role): bool => in_array($role, $roles, true));

    return $user;
  }

  private function createAcceptingLimiterFactory(): RateLimiterFactoryInterface
  {
    $rate_limit = new RateLimit(10, new \DateTimeImmutable('+1 hour'), true, 10);

    $limiter = $this->createStub(LimiterInterface::class);
    $limiter->method('consume')->willReturn($rate_limit);

    $factory = $this->createStub(RateLimiterFactoryInterface::class);
    $factory->method('create')->willReturn($limiter);

    return $factory;
  }

  private function createRejectingLimiterFactory(): RateLimiterFactoryInterface
  {
    $rate_limit = new RateLimit(0, new \DateTimeImmutable('+15 minutes'), false, 3);

    $limiter = $this->createStub(LimiterInterface::class);
    $limiter->method('consume')->willReturn($rate_limit);

    $factory = $this->createStub(RateLimiterFactoryInterface::class);
    $factory->method('create')->willReturn($limiter);

    return $factory;
  }

  #[Group('unit')]
  public function testContentNotFoundThrowsException(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(false);

    $processor = $this->buildProcessor(visibility_manager: $visibility);

    $this->expectException(ReportException::class);

    $processor->processReport(
      $this->createUserStub(),
      ContentType::Project,
      'nonexistent-id',
      'spam',
    );
  }

  #[Group('unit')]
  public function testInvalidCategoryThrowsException(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(5.0);

    $processor = $this->buildProcessor(
      trust_calculator: $trust,
      visibility_manager: $visibility,
    );

    $this->expectException(ReportException::class);

    $processor->processReport(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'nonexistent_category',
    );
  }

  #[Group('unit')]
  public function testTrustTooLowThrowsException(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(0.1);

    $processor = $this->buildProcessor(
      trust_calculator: $trust,
      visibility_manager: $visibility,
    );

    $this->expectException(ReportException::class);

    $processor->processReport(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'spam',
    );
  }

  #[Group('unit')]
  public function testCannotReportOwnContentThrowsException(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('reporter-id');

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(5.0);

    $processor = $this->buildProcessor(
      trust_calculator: $trust,
      visibility_manager: $visibility,
    );

    $this->expectException(ReportException::class);

    $processor->processReport(
      $this->createUserStub('reporter-id'),
      ContentType::Project,
      'project-id',
      'spam',
    );
  }

  #[Group('unit')]
  public function testDuplicateReportThrowsException(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('other-user');

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(5.0);

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('hasUserAlreadyReported')->willReturn(true);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      trust_calculator: $trust,
      visibility_manager: $visibility,
    );

    $this->expectException(ReportException::class);

    $processor->processReport(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'spam',
    );
  }

  #[Group('unit')]
  public function testSuccessfulReportCreation(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('other-user');

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(2.0);

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('hasUserAlreadyReported')->willReturn(false);
    $report_repo->method('getCumulativeTrustScore')->willReturn(2.0);

    $em = $this->createStub(EntityManagerInterface::class);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      trust_calculator: $trust,
      visibility_manager: $visibility,
      entity_manager: $em,
    );

    $result = $processor->processReport(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'spam',
      'This is spam',
    );

    $this->assertFalse($result['auto_hidden']);
  }

  #[Group('unit')]
  public function testCommentReportStoresCommentUuid(): void
  {
    $uuid = '00000000-0000-0000-0000-000000000010';

    $visibility = $this->createMock(ContentVisibilityManager::class);
    $visibility->expects($this->once())->method('contentExists')->with(ContentType::Comment, $uuid)->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('other-user');

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(2.0);

    $processor = $this->buildProcessor(trust_calculator: $trust, visibility_manager: $visibility);

    $report = $processor->processReport($this->createUserStub(), ContentType::Comment, $uuid, 'inappropriate')['report'];

    $this->assertSame('comment', $report->getContentType());
    $this->assertSame($uuid, $report->getContentId());
  }

  #[Group('unit')]
  public function testAutoHideTriggeredWhenThresholdReached(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('other-user');
    $visibility->method('isContentHidden')->willReturn(false);

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(5.0);

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('hasUserAlreadyReported')->willReturn(false);
    $report_repo->method('getCumulativeTrustScore')->willReturn(12.0);
    $report_repo->method('getRecentReportVelocity')->willReturn(2);

    $auto_mod = $this->createMock(AutoModerationService::class);
    $auto_mod->expects($this->once())
      ->method('autoHideContent')
      ->with(ContentType::Project, 'project-id', 12.0)
    ;

    $em = $this->createStub(EntityManagerInterface::class);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      trust_calculator: $trust,
      auto_moderation: $auto_mod,
      visibility_manager: $visibility,
      entity_manager: $em,
    );

    $result = $processor->processReport(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'spam',
    );

    $this->assertTrue($result['auto_hidden']);
  }

  /**
   * Reports at the threshold, by a reporter of trust $trust, on content owned by $owner.
   *
   * @return array{report: ContentReport, auto_hidden: bool}
   */
  private function reportAtThreshold(ContentType $content_type, ?User $owner, float $trust, int $expected_review_requests): array
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('owner-id');
    $visibility->method('isContentHidden')->willReturn(false);

    $trust_calculator = $this->createStub(TrustScoreCalculator::class);
    $trust_calculator->method('calculate')->willReturn($trust);

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('hasUserAlreadyReported')->willReturn(false);
    $report_repo->method('getCumulativeTrustScore')->willReturn(12.0);
    $report_repo->method('getRecentReportVelocity')->willReturn(2);

    $auto_mod = $this->createMock(AutoModerationService::class);
    $auto_mod->expects($this->never())->method('autoHideContent');
    $auto_mod->expects($this->exactly($expected_review_requests))->method('requestReview')->with($content_type, 'content-id');

    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('find')->willReturn($owner);

    return $this->buildProcessor(
      report_repository: $report_repo,
      trust_calculator: $trust_calculator,
      auto_moderation: $auto_mod,
      visibility_manager: $visibility,
      entity_manager: $em,
    )->processReport($this->createUserStub(), $content_type, 'content-id', 'other');
  }

  #[Group('unit')]
  public function testUserReportsNeverHideTheAccount(): void
  {
    $result = $this->reportAtThreshold(ContentType::User, $this->createUserStub('owner-id'), 5.0, 1);

    $this->assertFalse($result['auto_hidden']);
  }

  #[Group('unit')]
  public function testContentOfModeratorsIsNotAutoHidden(): void
  {
    $result = $this->reportAtThreshold(ContentType::Project, $this->createUserStub('owner-id', roles: ['ROLE_MODERATOR']), 5.0, 1);

    $this->assertFalse($result['auto_hidden']);
  }

  #[Group('unit')]
  public function testReviewIsRequestedOnlyWhenTheThresholdIsCrossed(): void
  {
    // 12.0 - 1.0 was already past the threshold: admins were told by an earlier report.
    $result = $this->reportAtThreshold(ContentType::User, $this->createUserStub('owner-id'), 1.0, 0);

    $this->assertFalse($result['auto_hidden']);
  }

  #[Group('unit')]
  public function testAlreadyHiddenContentCannotBeReported(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('isContentHidden')->willReturn(true);

    $processor = $this->buildProcessor(visibility_manager: $visibility);

    $this->expectException(ReportException::class);
    $this->expectExceptionCode(409);

    $processor->processReport(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'spam',
    );
  }

  #[Group('unit')]
  public function testRateLimitBurstRejectsReport(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('other-user');

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(5.0);

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('hasUserAlreadyReported')->willReturn(false);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      trust_calculator: $trust,
      visibility_manager: $visibility,
      burst_limiter: $this->createRejectingLimiterFactory(),
    );

    $this->expectException(ReportException::class);
    $this->expectExceptionCode(429);

    $processor->processReport(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'spam',
    );
  }

  #[Group('unit')]
  public function testRateLimitDailyRejectsReport(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('other-user');

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(5.0);

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('hasUserAlreadyReported')->willReturn(false);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      trust_calculator: $trust,
      visibility_manager: $visibility,
      daily_limiter: $this->createRejectingLimiterFactory(),
    );

    $this->expectException(ReportException::class);
    $this->expectExceptionCode(429);

    $processor->processReport(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'spam',
    );
  }

  #[Group('unit')]
  public function testAdminBypassesRateLimit(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('other-user');

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(100.0);

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('hasUserAlreadyReported')->willReturn(false);
    $report_repo->method('getCumulativeTrustScore')->willReturn(2.0);

    $em = $this->createStub(EntityManagerInterface::class);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      trust_calculator: $trust,
      visibility_manager: $visibility,
      entity_manager: $em,
      burst_limiter: $this->createRejectingLimiterFactory(),
      daily_limiter: $this->createRejectingLimiterFactory(),
    );

    $result = $processor->processReport(
      $this->createUserStub('admin-id', true, ['ROLE_ADMIN']),
      ContentType::Project,
      'project-id',
      'spam',
    );

    $this->assertFalse($result['auto_hidden']);
  }

  #[Group('unit')]
  public function testReportWeightCappedForNonAdmin(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('other-user');

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(8.0);

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('hasUserAlreadyReported')->willReturn(false);
    $report_repo->method('getCumulativeTrustScore')->willReturn(5.0);

    $em = $this->createStub(EntityManagerInterface::class);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      trust_calculator: $trust,
      visibility_manager: $visibility,
      entity_manager: $em,
    );

    $result = $processor->processReport(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'spam',
    );

    // Trust is 8.0 but capped at 5.0 for non-admin
    $report = $result['report'];
    $this->assertEqualsWithDelta(5.0, $report->getReporterTrustScore(), 0.01);
  }

  #[Group('unit')]
  public function testAdminReportWeightNotCapped(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('other-user');

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(100.0);

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('hasUserAlreadyReported')->willReturn(false);
    $report_repo->method('getCumulativeTrustScore')->willReturn(100.0);

    $em = $this->createStub(EntityManagerInterface::class);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      trust_calculator: $trust,
      visibility_manager: $visibility,
      entity_manager: $em,
      burst_limiter: $this->createAcceptingLimiterFactory(),
      daily_limiter: $this->createAcceptingLimiterFactory(),
    );

    $result = $processor->processReport(
      $this->createUserStub('admin-id', true, ['ROLE_ADMIN']),
      ContentType::Project,
      'project-id',
      'spam',
    );

    $this->assertEqualsWithDelta(100.0, $result['report']->getReporterTrustScore(), 0.01);
  }

  #[Group('unit')]
  public function testUnverifiedUserCannotReport(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);

    $processor = $this->buildProcessor(visibility_manager: $visibility);

    $this->expectException(ReportException::class);
    $this->expectExceptionCode(403);

    $processor->processReport(
      $this->createUserStub('user-id', false),
      ContentType::Project,
      'project-id',
      'spam',
    );
  }

  #[Group('unit')]
  public function testAcceptingReportBansContentOwner(): void
  {
    $report = $this->createStub(ContentReport::class);
    $report->method('getId')->willReturn('report-1');
    $report->method('getContentType')->willReturn('project');
    $report->method('getContentId')->willReturn('project-123');
    $report->method('getState')->willReturn(1);
    $report->method('getReporter')->willReturn($this->createUserStub('reporter-1'));

    $owner = $this->createStub(User::class);
    $owner->method('getId')->willReturn('owner-id');
    $owner->method('getProfileHidden')->willReturn(false);

    $visibility = $this->createMock(ContentVisibilityManager::class);
    $visibility->method('getContentOwnerId')->willReturn('owner-id');
    $visibility->expects($this->exactly(2))
      ->method('hideContent')
      ->with(
        $this->callback(function (ContentType $type): bool {
          static $call = 0;
          ++$call;

          return match ($call) {
            1 => ContentType::Project === $type,
            2 => ContentType::User === $type,
            default => false,
          };
        }),
        $this->callback(function (string $id): bool {
          static $call = 0;
          ++$call;

          return match ($call) {
            1 => 'project-123' === $id,
            2 => 'owner-id' === $id,
            default => false,
          };
        }),
      )
    ;

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('findReportsForContent')->willReturn([$report]);

    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('find')->willReturn($owner);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      visibility_manager: $visibility,
      entity_manager: $em,
    );

    $processor->resolveReport($report, $this->createUserStub('admin-id'), 'accept');
  }

  #[Group('unit')]
  public function testAcceptingReportSkipsBanForAlreadyBannedOwner(): void
  {
    $report = $this->createStub(ContentReport::class);
    $report->method('getId')->willReturn('report-1');
    $report->method('getContentType')->willReturn('project');
    $report->method('getContentId')->willReturn('project-123');
    $report->method('getState')->willReturn(1);
    $report->method('getReporter')->willReturn($this->createUserStub('reporter-1'));

    $owner = $this->createStub(User::class);
    $owner->method('getId')->willReturn('owner-id');
    $owner->method('getProfileHidden')->willReturn(true);

    $visibility = $this->createMock(ContentVisibilityManager::class);
    $visibility->method('getContentOwnerId')->willReturn('owner-id');
    // Only one call: hiding the project. Owner already banned, so no second call.
    $visibility->expects($this->once())
      ->method('hideContent')
      ->with(ContentType::Project, 'project-123')
    ;

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('findReportsForContent')->willReturn([$report]);

    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('find')->willReturn($owner);

    $persisted = [];
    $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
      $persisted[] = $entity;
    });

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      visibility_manager: $visibility,
      entity_manager: $em,
    );

    $processor->resolveReport($report, $this->createUserStub('admin-id'), 'accept');

    $bans = array_values(array_filter($persisted, static fn (object $e): bool => $e instanceof ContentModerationAction && ContentModerationAction::ACTION_ADMIN_BANNED === $e->getAction()));
    $this->assertCount(1, $bans, 'an admin ban is recorded even when the community hid the account already');
    $this->assertSame(['user', 'owner-id'], [$bans[0]->getContentType(), $bans[0]->getContentId()]);
  }

  #[Group('unit')]
  public function testAcceptingUserReportDoesNotDoubleBan(): void
  {
    $report = $this->createStub(ContentReport::class);
    $report->method('getId')->willReturn('report-1');
    $report->method('getContentType')->willReturn('user');
    $report->method('getContentId')->willReturn('bad-user-id');
    $report->method('getState')->willReturn(1);
    $report->method('getReporter')->willReturn($this->createUserStub('reporter-1'));

    $visibility = $this->createMock(ContentVisibilityManager::class);
    // Only one call for User content type — banContentOwner skips User type
    $visibility->expects($this->once())
      ->method('hideContent')
      ->with(ContentType::User, 'bad-user-id')
    ;

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('findReportsForContent')->willReturn([$report]);

    $em = $this->createStub(EntityManagerInterface::class);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      visibility_manager: $visibility,
      entity_manager: $em,
    );

    $processor->resolveReport($report, $this->createUserStub('admin-id'), 'accept');
  }

  #[DataProvider('provideBrigadingAlerts')]
  #[Group('unit')]
  public function testBrigadingDetectionSkipsAutoHide(bool $alerted, int $expected_notifications): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('other-user');
    $visibility->method('isContentHidden')->willReturn(false);

    $trust = $this->createStub(TrustScoreCalculator::class);
    $trust->method('calculate')->willReturn(3.0);

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('hasUserAlreadyReported')->willReturn(false);
    $report_repo->method('getCumulativeTrustScore')->willReturn(15.0);
    $report_repo->method('getRecentReportVelocity')->willReturn(6);
    $report_repo->method('hasBrigadingAlertForPendingReports')->willReturn($alerted);

    $auto_mod = $this->createMock(AutoModerationService::class);
    $auto_mod->expects($this->never())->method('autoHideContent');
    $auto_mod->expects($this->exactly($expected_notifications))
      ->method('notifyAdminsOfSuspectedBrigading')
      ->with(ContentType::Project, 'project-id', 15.0, 6)
    ;

    $em = $this->createStub(EntityManagerInterface::class);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      trust_calculator: $trust,
      auto_moderation: $auto_mod,
      visibility_manager: $visibility,
      entity_manager: $em,
    );

    $result = $processor->processReport(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'spam',
    );

    $this->assertFalse($result['auto_hidden']);
  }

  public static function provideBrigadingAlerts(): \Generator
  {
    // The score was past the threshold before this report in both cases.
    yield 'admins not told yet' => [false, 1];
    yield 'admins already told' => [true, 0];
  }

  /**
   * @return array{0: ContentReport, 1: ContentReport}
   */
  private function createPendingReports(string $content_type, string $content_id): array
  {
    $reports = [];
    foreach (['report-1', 'report-2'] as $id) {
      $report = new ContentReport();
      $report->setId($id);
      $report->setContentType($content_type);
      $report->setContentId($content_id);
      $report->setCategory('inappropriate');
      $reports[] = $report;
    }

    return [$reports[0], $reports[1]];
  }

  /**
   * @param list<object> $persisted
   */
  private function createRecordingEntityManager(array &$persisted, ?User $found_user): EntityManagerInterface
  {
    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('find')->willReturn($found_user);
    $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
      $persisted[] = $entity;
    });

    return $em;
  }

  /**
   * @param list<object> $persisted
   */
  private function assertOwnerWarned(array $persisted, User $owner, string $content_type, string $message, string $notification_action = ReportProcessor::NOTIFICATION_ADMIN_WARNING, string $audit_action = ContentModerationAction::ACTION_ADMIN_WARNED): void
  {
    $warnings = array_values(array_filter(
      $persisted,
      static fn (object $e): bool => $e instanceof ModerationNotification
        && $notification_action === $e->getModerationAction(),
    ));
    $this->assertCount(1, $warnings);
    $this->assertSame($owner, $warnings[0]->getUser());
    $this->assertSame($content_type, $warnings[0]->getContentType());
    $this->assertSame($message, $warnings[0]->getMessage());

    $audits = array_values(array_filter($persisted, static fn (object $e): bool => $e instanceof ContentModerationAction));
    $this->assertCount(1, $audits);
    $this->assertSame($audit_action, $audits[0]->getAction());
  }

  #[Group('unit')]
  public function testHideWarnHidesContentWarnsOwnerWithoutBan(): void
  {
    [$report, $related] = $this->createPendingReports('project', 'project-123');
    $owner = new User();

    $visibility = $this->createMock(ContentVisibilityManager::class);
    $visibility->method('getContentOwnerId')->willReturn('owner-id');
    // Exactly one hide: the project. No second call that would ban the owner.
    $visibility->expects($this->once())->method('hideContent')->with(ContentType::Project, 'project-123');
    $visibility->expects($this->never())->method('showContent');

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('findReportsForContent')->willReturn([$report, $related]);

    $persisted = [];
    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      visibility_manager: $visibility,
      entity_manager: $this->createRecordingEntityManager($persisted, $owner),
    );

    $processor->resolveReport($report, $this->createUserStub('admin-id'), ReportProcessor::ACTION_HIDE_WARN, '  Please keep it kind.  ');

    $this->assertSame(ReportState::Accepted->value, $report->getState());
    $this->assertSame(ReportState::Accepted->value, $related->getState());
    $this->assertFalse($owner->getProfileHidden());
    $this->assertOwnerWarned($persisted, $owner, 'project', 'Please keep it kind.', ReportProcessor::NOTIFICATION_ADMIN_HIDE_WARNING, ContentModerationAction::ACTION_ADMIN_HIDE_WARNED);
    $this->assertSame(['category' => 'inappropriate'], $this->ownerNotification($persisted)->getModerationReason());
  }

  #[Group('unit')]
  public function testAcceptTellsTheOwnerWhyTheContentWasHidden(): void
  {
    [$report] = $this->createPendingReports('studio', 'studio-1');
    $report->setCategory('inappropriate_content');
    $report->setFlaggedAssets([['type' => 'image', 'name' => '1731234567-My-Studio-card@1x.webp', 'score' => 0.999]]);

    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('getContentOwnerId')->willReturn('owner-id');
    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('findReportsForContent')->willReturn([$report]);

    $persisted = [];
    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      visibility_manager: $visibility,
      entity_manager: $this->createRecordingEntityManager($persisted, new User()),
    );

    $processor->resolveReport($report, $this->createUserStub('admin-id'), ReportProcessor::ACTION_ACCEPT);

    $notification = $this->ownerNotification($persisted);
    $this->assertSame(ReportProcessor::NOTIFICATION_ADMIN_HIDDEN, $notification->getModerationAction());
    $this->assertSame('', $notification->getMessage(), 'the API shows the translated default');
    $this->assertSame(['category' => 'inappropriate_content', 'cover' => true], $notification->getModerationReason());
  }

  /**
   * @param list<object> $persisted
   */
  private function ownerNotification(array $persisted): ModerationNotification
  {
    $notifications = array_values(array_filter($persisted, static fn (object $e): bool => $e instanceof ModerationNotification));
    $this->assertCount(1, $notifications);

    return $notifications[0];
  }

  #[Group('unit')]
  public function testWarnLeavesVisibilityAloneAndWarnsOwner(): void
  {
    [$report, $related] = $this->createPendingReports('comment', '42');
    $owner = new User();

    $visibility = $this->createMock(ContentVisibilityManager::class);
    $visibility->method('getContentOwnerId')->willReturn('owner-id');
    $visibility->expects($this->never())->method('hideContent');
    $visibility->expects($this->never())->method('showContent');

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('findReportsForContent')->willReturn([$report, $related]);

    $persisted = [];
    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      visibility_manager: $visibility,
      entity_manager: $this->createRecordingEntityManager($persisted, $owner),
    );

    $processor->resolveReport($report, $this->createUserStub('admin-id'), ReportProcessor::ACTION_WARN);

    $this->assertSame(ReportState::Accepted->value, $report->getState());
    $this->assertSame(ReportState::Accepted->value, $related->getState());
    $this->assertFalse($owner->getProfileHidden());
    // Empty message: the notification renders a translated default.
    $this->assertOwnerWarned($persisted, $owner, 'comment', '');
  }

  #[Group('unit')]
  public function testHideWarnOnUserClearsProfileTextsInsteadOfBanning(): void
  {
    [$report, $related] = $this->createPendingReports('user', 'reported-user-id');
    $reported_user = new User();
    $reported_user->setAbout('about text');
    $reported_user->setCurrentlyWorkingOn('working on text');

    $visibility = $this->createMock(ContentVisibilityManager::class);
    $visibility->method('getContentOwnerId')->willReturn('reported-user-id');
    $visibility->expects($this->never())->method('hideContent');

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('findReportsForContent')->willReturn([$report, $related]);

    $persisted = [];
    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      visibility_manager: $visibility,
      entity_manager: $this->createRecordingEntityManager($persisted, $reported_user),
    );

    $processor->resolveReport($report, $this->createUserStub('admin-id'), ReportProcessor::ACTION_HIDE_WARN, 'Warned');

    $this->assertNull($reported_user->getAbout());
    $this->assertNull($reported_user->getCurrentlyWorkingOn());
    $this->assertFalse($reported_user->getProfileHidden());
    $this->assertSame(ReportState::Accepted->value, $related->getState());
    $this->assertOwnerWarned($persisted, $reported_user, 'user', 'Warned');
  }

  /**
   * @param ContentType $content_type    type of the hidden content
   * @param bool        $hidden_by_admin whether an admin's hide or ban stands
   * @param string      $audit_action    the expected audit row
   */
  #[Group('unit')]
  #[DataProvider('provideRejectedReportsOnHiddenContent')]
  public function testRejectLiftsACommunityHideButNotAnAdminsDecision(ContentType $content_type, bool $hidden_by_admin, string $audit_action): void
  {
    // The community needs several reports to hide something, so another one is still pending.
    [$report, $related] = $this->createPendingReports($content_type->value, 'content-id');

    $visibility = $this->createMock(ContentVisibilityManager::class);
    $visibility->method('isContentHidden')->willReturn(true);
    $visibility->expects($hidden_by_admin ? $this->never() : $this->once())->method('showContent')->with($content_type, 'content-id');

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('findReportsForContent')->willReturn([$report, $related]);
    $action_repo = $this->createStub(ContentModerationActionRepository::class);
    $action_repo->method('isHiddenByAdmin')->willReturn($hidden_by_admin);

    $persisted = [];
    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      visibility_manager: $visibility,
      entity_manager: $this->createRecordingEntityManager($persisted, new User()),
      action_repository: $action_repo,
    );

    $processor->resolveReport($report, $this->createUserStub('admin-id'), ReportProcessor::ACTION_REJECT);

    $this->assertSame(ReportState::Rejected->value, $report->getState());
    $this->assertSame(ReportState::Rejected->value, $related->getState());
    $audits = array_values(array_filter($persisted, static fn (object $e): bool => $e instanceof ContentModerationAction));
    $this->assertCount(1, $audits);
    $this->assertSame($audit_action, $audits[0]->getAction());
  }

  /**
   * @return \Generator<string, array{ContentType, bool, string}>
   */
  public static function provideRejectedReportsOnHiddenContent(): \Generator
  {
    yield 'project hidden by the community' => [ContentType::Project, false, ContentModerationAction::ACTION_ADMIN_REVERSED];
    yield 'project hidden by an admin' => [ContentType::Project, true, ContentModerationAction::ACTION_REPORT_REJECTED];
    yield 'account hidden by the community' => [ContentType::User, false, ContentModerationAction::ACTION_ADMIN_REVERSED];
    yield 'account banned by an admin' => [ContentType::User, true, ContentModerationAction::ACTION_REPORT_REJECTED];
  }

  #[Group('unit')]
  public function testOnlyTheReportersOfResolvedReportsAreNotified(): void
  {
    [$report, $related] = $this->createPendingReports('project', 'project-123');
    $report->setReporter($this->createUserStub('reporter-1'));
    $related->setReporter($this->createUserStub('reporter-2'));
    // Accepted long ago, its reporter was told so then.
    [$earlier] = $this->createPendingReports('project', 'project-123');
    $earlier->setId('report-0');
    $earlier->setReporter($this->createUserStub('reporter-0'));
    $earlier->setState(ReportState::Accepted->value);

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('findReportsForContent')->willReturn([$earlier, $report, $related]);

    $persisted = [];
    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      entity_manager: $this->createRecordingEntityManager($persisted, null),
    );

    $processor->resolveReport($report, $this->createUserStub('admin-id'), ReportProcessor::ACTION_REJECT);

    $notified = [];
    foreach ($persisted as $entity) {
      if ($entity instanceof ModerationNotification) {
        $notified[(string) $entity->getUser()->getId()] = $entity->getModerationAction();
      }
    }
    $this->assertSame(['reporter-1' => 'report_rejected', 'reporter-2' => 'report_rejected'], $notified);
    $this->assertSame(ReportState::Accepted->value, $earlier->getState());
  }

  /**
   * @param bool   $hidden_by_admin whether an admin's hide stands, so the project stays hidden
   * @param string $reject_audit    the audit row of the reject itself
   */
  #[Group('unit')]
  #[DataProvider('provideRejectNotForKids')]
  public function testRejectNotForKidsRejectsLikeRejectAndMarksTheProject(bool $hidden_by_admin, string $reject_audit): void
  {
    [$report, $related] = $this->createPendingReports('project', 'project-123');
    $report->setReporter($this->createUserStub('reporter-1'));
    $related->setReporter($this->createUserStub('reporter-2'));
    $project = new Project();

    $visibility = $this->createMock(ContentVisibilityManager::class);
    $visibility->method('isContentHidden')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('owner-id');
    $visibility->expects($hidden_by_admin ? $this->never() : $this->once())->method('showContent')->with(ContentType::Project, 'project-123');

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('findReportsForContent')->willReturn([$report, $related]);
    $action_repo = $this->createStub(ContentModerationActionRepository::class);
    $action_repo->method('isHiddenByAdmin')->willReturn($hidden_by_admin);

    $persisted = [];
    $em = $this->createStub(EntityManagerInterface::class);
    $owner = $this->createUserStub('owner-id');
    $em->method('find')->willReturnCallback(static fn (string $class): object => Project::class === $class ? $project : $owner);
    $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
      $persisted[] = $entity;
    });

    $processor = $this->buildProcessor(report_repository: $report_repo, visibility_manager: $visibility, entity_manager: $em, action_repository: $action_repo);
    $processor->resolveReport($report, $this->createUserStub('admin-id'), ReportProcessor::ACTION_REJECT_NOT_FOR_KIDS);

    $this->assertSame(Project::NOT_FOR_KIDS_MODERATOR, $project->getNotForKids());
    $this->assertSame(ReportState::Rejected->value, $report->getState());
    $this->assertSame(ReportState::Rejected->value, $related->getState());
    $audits = array_map(static fn (ContentModerationAction $a): string => $a->getAction(), array_values(array_filter($persisted, static fn (object $e): bool => $e instanceof ContentModerationAction)));
    $this->assertSame([$reject_audit, ContentModerationAction::ACTION_ADMIN_NOT_FOR_KIDS], $audits);
    $notified = [];
    foreach ($persisted as $entity) {
      if ($entity instanceof ModerationNotification) {
        $notified[(string) $entity->getUser()->getId()] = $entity->getModerationAction();
      }
    }
    $this->assertSame(['reporter-1' => 'report_rejected', 'reporter-2' => 'report_rejected'], $notified, 'the reporters are told, the owner is not');
  }

  /**
   * @return \Generator<string, array{bool, string}>
   */
  public static function provideRejectNotForKids(): \Generator
  {
    yield 'hidden by the community' => [false, ContentModerationAction::ACTION_ADMIN_REVERSED];
    yield 'hidden by an admin' => [true, ContentModerationAction::ACTION_REPORT_REJECTED];
  }

  #[Group('unit')]
  public function testRejectNotForKidsRefusesOtherContent(): void
  {
    [$report] = $this->createPendingReports('comment', '42');

    try {
      $this->buildProcessor()->resolveReport($report, $this->createUserStub('admin-id'), ReportProcessor::ACTION_REJECT_NOT_FOR_KIDS);
      $this->fail('Expected an InvalidArgumentException');
    } catch (\InvalidArgumentException) {
      $this->assertSame(ReportState::New->value, $report->getState());
    }
  }

  #[Group('unit')]
  public function testUnknownResolveActionThrows(): void
  {
    [$report] = $this->createPendingReports('project', 'project-123');

    $this->expectException(\InvalidArgumentException::class);
    $this->buildProcessor()->resolveReport($report, $this->createUserStub('admin-id'), 'ban_everyone');
  }
}
