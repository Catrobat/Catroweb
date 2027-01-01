<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Studio;

use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioJoinRequest;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ProjectRepository;
use App\DB\EntityRepository\Studios\StudioActivityRepository;
use App\DB\EntityRepository\Studios\StudioInviteRepository;
use App\DB\EntityRepository\Studios\StudioJoinRequestRepository;
use App\DB\EntityRepository\Studios\StudioProjectRepository;
use App\DB\EntityRepository\Studios\StudioRepository;
use App\DB\EntityRepository\Studios\StudioUserRepository;
use App\DB\EntityRepository\User\Comment\UserCommentRepository;
use App\Storage\Images\ImageVariantGenerator;
use App\Storage\Images\ImageVariantUrlBuilder;
use App\Studio\StudioManager;
use App\User\Notification\NotificationManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * @internal
 */
#[CoversClass(StudioManager::class)]
final class StudioContextBatchTest extends TestCase
{
  #[Group('unit')]
  public function testBatchLookupsAreScopedToViewerAndPendingCountsToActiveAdmins(): void
  {
    $viewer = new User();
    $admin_studio = new Studio()->setId('admin');
    $banned_studio = new Studio()->setId('banned');
    $admin = new StudioUser()->setStudio($admin_studio)->setRole(StudioUser::ROLE_ADMIN)->setStatus(StudioUser::STATUS_ACTIVE);
    $banned = new StudioUser()->setStudio($banned_studio)->setRole(StudioUser::ROLE_ADMIN)->setStatus(StudioUser::STATUS_BANNED);
    $request = new StudioJoinRequest()->setStudio($banned_studio);
    $request->setStatus(StudioJoinRequest::STATUS_DECLINED);
    $memberships = $this->createMock(StudioUserRepository::class);
    $memberships->expects($this->once())->method('findBy')->with(['studio' => ['admin', 'banned', 'empty'], 'user' => $viewer])->willReturn([$admin, $banned]);
    $requests = $this->createMock(StudioJoinRequestRepository::class);
    $requests->expects($this->once())->method('findBy')->with(['studio' => ['admin', 'banned', 'empty'], 'user' => $viewer])->willReturn([$request]);
    $requests->expects($this->once())->method('countPendingJoinRequestsBatch')->with(['admin'])->willReturn(['admin' => 2]);

    $context = $this->createManager(studio_user_repository: $memberships, join_request_repository: $requests)->findStudioUserContextBatch(['admin', 'banned', 'empty'], $viewer);
    $this->assertSame(['admin' => $admin, 'banned' => $banned], $context['memberships']);
    $this->assertSame(['banned' => $request], $context['requests']);
    $this->assertSame(['admin' => 2], $context['pending_counts']);
  }

  #[Group('unit')]
  public function testEmptyPageDoesNotQueryMembershipsOrRequests(): void
  {
    $memberships = $this->createMock(StudioUserRepository::class);
    $memberships->expects($this->never())->method('findBy');
    $requests = $this->createMock(StudioJoinRequestRepository::class);
    $requests->expects($this->never())->method('findBy');
    $requests->expects($this->never())->method('countPendingJoinRequestsBatch');

    $context = $this->createManager(studio_user_repository: $memberships, join_request_repository: $requests)->findStudioUserContextBatch([], new User());
    $this->assertSame(['memberships' => [], 'requests' => [], 'pending_counts' => []], $context);
  }

  #[Group('unit')]
  public function testDetailPendingCountDoesNotHydrateRequests(): void
  {
    $studio = new Studio();
    $requests = $this->createMock(StudioJoinRequestRepository::class);
    $requests->expects($this->once())->method('count')->with(['studio' => $studio, 'status' => StudioJoinRequest::STATUS_PENDING])->willReturn(4);
    $requests->expects($this->never())->method('findPendingJoinRequests');

    $this->assertSame(4, $this->createManager(join_request_repository: $requests)->countPendingJoinRequests($studio));
  }

  private function createManager(
    ?StudioActivityRepository $studio_activity_repository = null,
    ?StudioUserRepository $studio_user_repository = null,
    ?ProjectRepository $program_repository = null,
    ?StudioJoinRequestRepository $join_request_repository = null,
  ): StudioManager {
    return new StudioManager(
      $this->createStub(EntityManagerInterface::class),
      $this->createStub(StudioRepository::class),
      $studio_activity_repository ?? $this->createStub(StudioActivityRepository::class),
      $this->createStub(StudioProjectRepository::class),
      $studio_user_repository ?? $this->createStub(StudioUserRepository::class),
      $this->createStub(UserCommentRepository::class),
      $join_request_repository ?? $this->createStub(StudioJoinRequestRepository::class),
      $program_repository ?? $this->createStub(ProjectRepository::class),
      $this->createStub(ParameterBagInterface::class),
      $this->createStub(NotificationManager::class),
      $this->createStub(ImageVariantGenerator::class),
      $this->createStub(ImageVariantUrlBuilder::class),
      $this->createStub(StudioInviteRepository::class),
    );
  }
}
