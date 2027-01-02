<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Moderation;

use App\DB\Entity\Moderation\ContentAppeal;
use App\DB\Entity\Moderation\ContentReport;
use App\DB\Entity\User\Notifications\ModerationNotification;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Moderation\ContentAppealRepository;
use App\DB\EntityRepository\Moderation\ContentReportRepository;
use App\DB\Enum\AppealState;
use App\DB\Enum\ContentType;
use App\DB\Enum\ReportState;
use App\Moderation\AppealException;
use App\Moderation\AppealProcessor;
use App\Moderation\ContentVisibilityManager;
use App\Moderation\TrustScoreCalculator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @internal
 */
#[CoversClass(AppealProcessor::class)]
final class AppealProcessorTest extends TestCase
{
  private function buildProcessor(
    ?ContentAppealRepository $appeal_repository = null,
    ?ContentReportRepository $report_repository = null,
    ?ContentVisibilityManager $visibility_manager = null,
    ?EntityManagerInterface $entity_manager = null,
    ?TrustScoreCalculator $trust_calculator = null,
    ?RateLimiterFactory $appeal_daily_limiter = null,
  ): AppealProcessor {
    return new AppealProcessor(
      $appeal_repository ?? $this->createStub(ContentAppealRepository::class),
      $report_repository ?? $this->createStub(ContentReportRepository::class),
      $visibility_manager ?? $this->createStub(ContentVisibilityManager::class),
      $entity_manager ?? $this->createStub(EntityManagerInterface::class),
      $trust_calculator ?? $this->createStub(TrustScoreCalculator::class),
      $appeal_daily_limiter ?? new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage()),
    );
  }

  private function createSingleAppealLimiter(): RateLimiterFactory
  {
    return new RateLimiterFactory(
      ['id' => 'appeal', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '24 hours'],
      new InMemoryStorage(),
    );
  }

  private function createUserStub(string $id = 'appellant-id'): User
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn($id);

    return $user;
  }

  private function createValidVisibility(string $owner_id = 'appellant-id'): ContentVisibilityManager
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('isContentHidden')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn($owner_id);

    return $visibility;
  }

  #[Group('unit')]
  public function testEmptyReasonThrowsException(): void
  {
    $processor = $this->buildProcessor();

    $this->expectException(AppealException::class);
    $this->expectExceptionCode(AppealException::CODE_REASON_REQUIRED);

    $processor->processAppeal(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      '',
    );
  }

  #[Group('unit')]
  public function testWhitespaceOnlyReasonThrowsException(): void
  {
    $processor = $this->buildProcessor();

    $this->expectException(AppealException::class);
    $this->expectExceptionCode(AppealException::CODE_REASON_REQUIRED);

    $processor->processAppeal(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      '   ',
    );
  }

  #[Group('unit')]
  public function testContentNotFoundThrowsException(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(false);

    $processor = $this->buildProcessor(visibility_manager: $visibility);

    $this->expectException(AppealException::class);
    $this->expectExceptionCode(AppealException::CODE_NOT_FOUND);

    $processor->processAppeal(
      $this->createUserStub(),
      ContentType::Project,
      'nonexistent-id',
      'This is my content',
    );
  }

  #[Group('unit')]
  public function testDeletedContentThrowsException(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('isRemoved')->willReturn(true);
    $visibility->method('isContentHidden')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn('appellant-id');

    $processor = $this->buildProcessor(visibility_manager: $visibility);

    $this->expectException(AppealException::class);
    $this->expectExceptionCode(AppealException::CODE_NOT_FOUND);

    $processor->processAppeal(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'This is my content',
    );
  }

  #[Group('unit')]
  public function testContentNotHiddenThrowsException(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('isContentHidden')->willReturn(false);

    $processor = $this->buildProcessor(visibility_manager: $visibility);

    $this->expectException(AppealException::class);
    $this->expectExceptionCode(AppealException::CODE_NOT_HIDDEN);

    $processor->processAppeal(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'This is my content',
    );
  }

  #[Group('unit')]
  public function testNonOwnerThrowsException(): void
  {
    $visibility = $this->createValidVisibility('other-owner');

    $processor = $this->buildProcessor(visibility_manager: $visibility);

    $this->expectException(AppealException::class);
    $this->expectExceptionCode(AppealException::CODE_NOT_OWNER);

    $processor->processAppeal(
      $this->createUserStub('not-the-owner'),
      ContentType::Project,
      'project-id',
      'This is my content',
    );
  }

  #[Group('unit')]
  #[TestWith([ContentType::Project])]
  #[TestWith([ContentType::Comment])]
  #[TestWith([ContentType::User])]
  public function testContentWithoutOwnerThrowsException(ContentType $content_type): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('contentExists')->willReturn(true);
    $visibility->method('isContentHidden')->willReturn(true);
    $visibility->method('getContentOwnerId')->willReturn(null);

    $processor = $this->buildProcessor(visibility_manager: $visibility);

    $this->expectException(AppealException::class);
    $this->expectExceptionCode(AppealException::CODE_NOT_OWNER);

    $processor->processAppeal(
      $this->createUserStub(),
      $content_type,
      'content-id',
      'This is my content',
    );
  }

  #[Group('unit')]
  public function testPendingAppealExistsThrowsException(): void
  {
    $visibility = $this->createValidVisibility();

    $appeal_repo = $this->createStub(ContentAppealRepository::class);
    $appeal_repo->method('hasExistingAppeal')->willReturn(true);

    $processor = $this->buildProcessor(
      appeal_repository: $appeal_repo,
      visibility_manager: $visibility,
    );

    $this->expectException(AppealException::class);
    $this->expectExceptionCode(AppealException::CODE_ALREADY_PENDING);

    $processor->processAppeal(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'This is my content',
    );
  }

  #[Group('unit')]
  public function testSuccessfulAppealCreation(): void
  {
    $visibility = $this->createValidVisibility();

    $appeal_repo = $this->createStub(ContentAppealRepository::class);
    $appeal_repo->method('hasExistingAppeal')->willReturn(false);

    $em = $this->createStub(EntityManagerInterface::class);

    $processor = $this->buildProcessor(
      appeal_repository: $appeal_repo,
      visibility_manager: $visibility,
      entity_manager: $em,
    );

    $result = $processor->processAppeal(
      $this->createUserStub(),
      ContentType::Project,
      'project-id',
      'This content was incorrectly flagged',
    );

    $this->assertSame('project', $result->getContentType());
    $this->assertSame('project-id', $result->getContentId());
    $this->assertSame('This content was incorrectly flagged', $result->getReason());
    $this->assertSame(AppealState::Pending->value, $result->getState());
  }

  #[Group('unit')]
  public function testRejectedAppealDoesNotUseUpTheDailyLimit(): void
  {
    $appeal_repo = $this->createStub(ContentAppealRepository::class);
    $appeal_repo->method('hasExistingAppeal')->willReturnOnConsecutiveCalls(true, false);

    $limiter = $this->createSingleAppealLimiter();
    $processor = $this->buildProcessor(
      appeal_repository: $appeal_repo,
      visibility_manager: $this->createValidVisibility(),
      appeal_daily_limiter: $limiter,
    );

    try {
      $processor->processAppeal($this->createUserStub(), ContentType::Project, 'pending-id', 'My reason');
      $this->fail('A second pending appeal must be rejected');
    } catch (AppealException $e) {
      $this->assertSame(AppealException::CODE_ALREADY_PENDING, $e->getCode());
    }

    $appeal = $processor->processAppeal($this->createUserStub(), ContentType::Project, 'other-id', 'My reason');

    $this->assertSame('other-id', $appeal->getContentId());
    $this->assertSame(0, $limiter->create('appellant-id')->consume(0)->getRemainingTokens());
  }

  #[Group('unit')]
  public function testExhaustedDailyLimitRejectsAValidAppeal(): void
  {
    $limiter = $this->createSingleAppealLimiter();
    $limiter->create('appellant-id')->consume();

    $em = $this->createMock(EntityManagerInterface::class);
    $em->expects($this->never())->method('persist');

    $processor = $this->buildProcessor(
      visibility_manager: $this->createValidVisibility(),
      entity_manager: $em,
      appeal_daily_limiter: $limiter,
    );

    $this->expectException(AppealException::class);
    $this->expectExceptionCode(AppealException::CODE_RATE_LIMITED);

    $processor->processAppeal($this->createUserStub(), ContentType::Project, 'project-id', 'My reason');
  }

  #[Group('unit')]
  public function testApproveAppealShowsContent(): void
  {
    $visibility = $this->createMock(ContentVisibilityManager::class);
    $visibility->expects($this->once())
      ->method('showContent')
      ->with(ContentType::Project, 'project-id')
    ;

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('findReportsForContent')->willReturn([]);

    $trust = $this->createStub(TrustScoreCalculator::class);
    $em = $this->createStub(EntityManagerInterface::class);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      visibility_manager: $visibility,
      entity_manager: $em,
      trust_calculator: $trust,
    );

    $appeal = new ContentAppeal();
    $appeal->setContentType('project');
    $appeal->setContentId('project-id');
    $appeal->setAppellant($this->createUserStub());

    $processor->approveAppeal($appeal, $this->createUserStub('admin-id'));

    $this->assertSame(AppealState::Approved->value, $appeal->getState());
  }

  #[Group('unit')]
  #[TestWith([false, 'Your content is now visible again.'])]
  #[TestWith([true, 'Your content will be visible again when your account is no longer suspended.'])]
  public function testTheNotificationSaysWhetherTheContentIsVisible(bool $still_hidden, string $expected): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);
    $visibility->method('isContentHidden')->willReturn($still_hidden);
    $notifications = [];
    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('persist')->willReturnCallback(static function (object $entity) use (&$notifications): void {
      if ($entity instanceof ModerationNotification) {
        $notifications[] = $entity;
      }
    });

    $appeal = new ContentAppeal();
    $appeal->setContentType('project');
    $appeal->setContentId('project-id');
    $appeal->setAppellant($this->createUserStub());
    $this->buildProcessor(visibility_manager: $visibility, entity_manager: $em)->approveAppeal($appeal, $this->createUserStub('admin-id'));

    $this->assertCount(1, $notifications);
    $this->assertStringContainsString($expected, $notifications[0]->getMessage());
    $this->assertSame(['name' => null, 'note' => null, 'still_hidden' => $still_hidden], $notifications[0]->getModerationReason());
  }

  #[Group('unit')]
  public function testRejectAppealKeepsContentHidden(): void
  {
    $visibility = $this->createMock(ContentVisibilityManager::class);
    $visibility->expects($this->never())->method('showContent');
    $visibility->method('getContentName')->willReturn('Test Project');

    $notifications = [];
    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('persist')->willReturnCallback(static function (object $entity) use (&$notifications): void {
      if ($entity instanceof ModerationNotification) {
        $notifications[] = $entity;
      }
    });

    $processor = $this->buildProcessor(
      visibility_manager: $visibility,
      entity_manager: $em,
    );

    $appeal = new ContentAppeal();
    $appeal->setContentType('project');
    $appeal->setContentId('project-id');
    $appeal->setAppellant($this->createUserStub());

    $processor->rejectAppeal($appeal, $this->createUserStub('admin-id'), 'Violation confirmed');

    $this->assertSame(AppealState::Rejected->value, $appeal->getState());
    $this->assertSame('Violation confirmed', $appeal->getResolutionNote());
    $this->assertCount(1, $notifications);
    $this->assertSame('Your appeal for project "Test Project" has been rejected. Reason: Violation confirmed', $notifications[0]->getMessage());
    $this->assertSame(['name' => 'Test Project', 'note' => 'Violation confirmed', 'still_hidden' => false], $notifications[0]->getModerationReason());
  }

  #[Group('unit')]
  public function testApproveAppealRejectsNewReports(): void
  {
    $visibility = $this->createStub(ContentVisibilityManager::class);

    $reporter = $this->createUserStub('reporter-id');
    $new_report = new ContentReport();
    $new_report->setReporter($reporter);
    $new_report->setState(ReportState::New->value);

    $accepted_report = new ContentReport();
    $accepted_report->setReporter($reporter);
    $accepted_report->setState(ReportState::Accepted->value);

    $report_repo = $this->createStub(ContentReportRepository::class);
    $report_repo->method('findReportsForContent')->willReturn([$new_report, $accepted_report]);

    $trust = $this->createStub(TrustScoreCalculator::class);
    $em = $this->createStub(EntityManagerInterface::class);

    $processor = $this->buildProcessor(
      report_repository: $report_repo,
      visibility_manager: $visibility,
      entity_manager: $em,
      trust_calculator: $trust,
    );

    $appeal = new ContentAppeal();
    $appeal->setContentType('project');
    $appeal->setContentId('project-id');
    $appeal->setAppellant($this->createUserStub());

    $processor->approveAppeal($appeal, $this->createUserStub('admin-id'));

    // New reports should be rejected, accepted reports left unchanged
    $this->assertSame(ReportState::Rejected->value, $new_report->getState());
    $this->assertSame(ReportState::Accepted->value, $accepted_report->getState());
  }

  #[Group('unit')]
  public function testResolveAppealWithNullAppellantDoesNotThrowTypeError(): void
  {
    $appeal = new ContentAppeal();
    $appeal->setContentType('project');
    $appeal->setContentId('project-id');
    // Appellant is left null (e.g. user was deleted)

    $persisted = [];
    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('persist')->willReturnCallback(function (object $entity) use (&$persisted): void {
      $persisted[] = $entity;
    });

    $processor = $this->buildProcessor(
      entity_manager: $em,
    );

    $admin = $this->createUserStub('admin-id');
    $processor->approveAppeal($appeal, $admin);
    $processor->rejectAppeal($appeal, $admin);

    self::assertNotEmpty($persisted);
    foreach ($persisted as $entity) {
      self::assertNotInstanceOf(ModerationNotification::class, $entity);
    }
  }

  #[Group('unit')]
  public function testProcessAppealThrowsLogicExceptionWhenAppellantHasNoId(): void
  {
    $processor = $this->buildProcessor();

    $this->expectException(\LogicException::class);
    $processor->processAppeal(new User(), ContentType::Project, 'project-id', 'My appeal reason');
  }
}
