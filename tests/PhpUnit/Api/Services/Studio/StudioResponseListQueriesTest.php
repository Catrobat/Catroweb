<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Studio;

use App\Api\Services\Studio\StudioResponseManager;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioJoinRequest;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\User;
use App\Project\ProjectManager;
use App\Studio\StudioManager;
use App\User\UserAvatarService;
use OpenAPI\Server\Service\SerializerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(StudioResponseManager::class)]
#[Group('unit')]
final class StudioResponseListQueriesTest extends TestCase
{
  public function testListLoadsCountsAndViewerContextOnceForAllStudios(): void
  {
    $admin_studio = $this->studio('admin-studio');
    $member_studio = $this->studio('member-studio');
    $banned_studio = $this->studio('banned-studio');
    $requested_studio = $this->studio('requested-studio');
    $empty_studio = $this->studio('empty-studio');
    $viewer = new User();
    $ids = ['admin-studio', 'member-studio', 'banned-studio', 'requested-studio', 'empty-studio'];

    $studio_manager = $this->createMock(StudioManager::class);
    $studio_manager->expects($this->once())->method('countStudioStatsBatch')->with($ids, $viewer)->willReturn([
      'users' => ['admin-studio' => 3],
      'projects' => ['admin-studio' => 2],
      'activities' => [],
      'comments' => ['member-studio' => 4],
    ]);
    $studio_manager->expects($this->once())->method('loadViewerStudioContextBatch')->with($ids, $viewer)->willReturn([
      'memberships' => [
        'admin-studio' => ['role' => StudioUser::ROLE_ADMIN, 'status' => StudioUser::STATUS_ACTIVE],
        'member-studio' => ['role' => StudioUser::ROLE_MEMBER, 'status' => StudioUser::STATUS_ACTIVE],
        'banned-studio' => ['role' => StudioUser::ROLE_MEMBER, 'status' => StudioUser::STATUS_BANNED],
      ],
      'join_requests' => ['requested-studio' => StudioJoinRequest::STATUS_PENDING],
      'pending_counts' => ['admin-studio' => 5],
    ]);
    // Nothing is looked up per studio: neither the viewer's context nor a count missing from the batch.
    foreach (['findStudioUser', 'findPendingJoinRequests', 'findJoinRequestByUserAndStudio', 'countStudioUsers', 'countStudioProjects', 'countStudioActivities', 'countStudioComments'] as $method) {
      $studio_manager->expects($this->never())->method($method);
    }

    $responses = $this->responseManager($studio_manager)->createStudioResponses(
      [$admin_studio, $member_studio, $banned_studio, $requested_studio, $empty_studio],
      $viewer
    );

    [$admin, $member, $banned, $requested, $empty] = $responses;
    $this->assertSame([3, 2, 0, 0], [$admin->getMembersCount(), $admin->getProjectsCount(), $admin->getActivitiesCount(), $admin->getCommentsCount()]);
    $this->assertTrue($admin->isIsMember());
    $this->assertSame(StudioUser::ROLE_ADMIN, $admin->getUserRole());
    $this->assertSame(5, $admin->getPendingJoinRequestsCount());
    $this->assertNull($admin->getJoinRequestStatus());

    $this->assertTrue($member->isIsMember());
    $this->assertSame(StudioUser::ROLE_MEMBER, $member->getUserRole());
    $this->assertNull($member->getPendingJoinRequestsCount());
    $this->assertSame(4, $member->getCommentsCount());

    $this->assertFalse($banned->isIsMember());
    $this->assertTrue($banned->isIsBanned());
    $this->assertNull($banned->getUserRole());

    $this->assertFalse($requested->isIsMember());
    $this->assertSame(StudioJoinRequest::STATUS_PENDING, $requested->getJoinRequestStatus());

    $this->assertFalse($empty->isIsMember());
    $this->assertFalse($empty->isIsBanned());
    $this->assertSame([0, 0, 0, 0], [$empty->getMembersCount(), $empty->getProjectsCount(), $empty->getActivitiesCount(), $empty->getCommentsCount()]);
  }

  public function testListForGuestLoadsNoViewerContext(): void
  {
    $studio_manager = $this->createMock(StudioManager::class);
    $studio_manager->expects($this->once())->method('countStudioStatsBatch')->with(['studio-1'], null)->willReturn([
      'users' => ['studio-1' => 1], 'projects' => [], 'activities' => [], 'comments' => [],
    ]);
    $studio_manager->expects($this->never())->method('loadViewerStudioContextBatch');
    $studio_manager->expects($this->never())->method('countStudioProjects');

    $responses = $this->responseManager($studio_manager)->createStudioResponses([$this->studio('studio-1')]);

    $this->assertCount(1, $responses);
    $this->assertSame(1, $responses[0]->getMembersCount());
    $this->assertSame(0, $responses[0]->getProjectsCount());
    $this->assertNull($responses[0]->isIsMember());
  }

  private function studio(string $id): Studio
  {
    return (new Studio())->setId($id)->setName($id)->setDescription('')->setIsPublic(true)->setAllowComments(true);
  }

  private function responseManager(StudioManager&MockObject $studio_manager): StudioResponseManager
  {
    return new StudioResponseManager(
      $this->createStub(TranslatorInterface::class),
      $this->createStub(SerializerInterface::class),
      $this->createStub(CacheItemPoolInterface::class),
      $this->createStub(UrlGeneratorInterface::class),
      $this->createStub(ParameterBagInterface::class),
      $studio_manager,
      $this->createStub(ProjectManager::class),
      $this->createStub(UserAvatarService::class),
    );
  }
}
