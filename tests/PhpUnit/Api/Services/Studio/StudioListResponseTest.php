<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Studio;

use App\Api\Services\Studio\StudioResponseManager;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\Studio\StudioJoinRequest;
use App\DB\Entity\Studio\StudioProject;
use App\DB\Entity\Studio\StudioUser;
use App\DB\Entity\User\User;
use App\Project\ProjectManager;
use App\Studio\StudioManager;
use App\User\UserAvatarService;
use App\Utils\ElapsedTimeStringFormatter;
use OpenAPI\Server\Service\SerializerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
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
final class StudioListResponseTest extends TestCase
{
  #[DataProvider('provideViewers')]
  public function testListsUseBatchDataWithoutPerStudioLookups(?string $status, ?string $role, bool $signed_in): void
  {
    $viewer = $signed_in ? new User() : null;
    $first = new Studio()->setId('first')->setName('First')->setDescription('First studio');
    $empty = new Studio()->setId('empty')->setName('Empty')->setDescription('Empty studio')
      ->setCreatedOn(new \DateTime('2026-01-02 03:04:05', new \DateTimeZone('UTC')))
    ;
    $memberships = [];
    if (null !== $status && null !== $role) {
      $memberships['first'] = new StudioUser()->setStudio($first)->setStatus($status)->setRole($role);
    }
    $request = new StudioJoinRequest()->setStudio($first);
    $request->setStatus(StudioJoinRequest::STATUS_PENDING);
    $manager = $this->createMock(StudioManager::class);
    $manager->expects($this->once())->method('countStudioStatsBatch')->with(['first', 'empty'], $viewer)->willReturn([
      'users' => ['first' => 3], 'projects' => ['first' => 2], 'activities' => ['first' => 4], 'comments' => ['first' => 1],
    ]);
    $manager->expects($signed_in ? $this->once() : $this->never())->method('findStudioUserContextBatch')->with(['first', 'empty'], $viewer)->willReturn([
      'memberships' => $memberships, 'requests' => ['first' => $request], 'pending_counts' => ['first' => 5],
    ]);
    foreach (['countStudioUsers', 'countStudioProjects', 'countStudioActivities', 'countStudioComments', 'findStudioUser', 'findJoinRequestByUserAndStudio', 'findPendingJoinRequests', 'countPendingJoinRequests'] as $method) {
      $manager->expects($this->never())->method($method);
    }
    $manager->expects($this->exactly(2))->method('getCoverVariants')->willReturn(null);

    $response = $this->responseManager($manager)->createStudioListResponse([$first, $empty], true, $viewer);
    $data = $response->getData();
    $this->assertNotNull($data);
    $this->assertCount(2, $data);
    $this->assertSame(3, $data[0]->getMembersCount());
    $this->assertSame(2, $data[0]->getProjectsCount());
    $this->assertSame(4, $data[0]->getActivitiesCount());
    $this->assertSame(1, $data[0]->getCommentsCount());
    $this->assertSame(0, $data[1]->getMembersCount());
    $this->assertSame(0, $data[1]->getProjectsCount());
    $this->assertSame(0, $data[1]->getActivitiesCount());
    $this->assertSame(0, $data[1]->getCommentsCount());
    $this->assertSame(base64_encode('2026-01-02T03:04:05.000000+00:00|empty'), $response->getNextCursor());
    if ($signed_in) {
      $this->assertSame(StudioUser::STATUS_ACTIVE === $status, $data[0]->isIsMember());
      $this->assertSame(StudioUser::STATUS_BANNED === $status, $data[0]->isIsBanned());
      $this->assertSame(StudioUser::STATUS_ACTIVE === $status ? $role : null, $data[0]->getUserRole());
      $this->assertSame(StudioUser::STATUS_ACTIVE === $status && StudioUser::ROLE_ADMIN === $role ? 5 : null, $data[0]->getPendingJoinRequestsCount());
      $this->assertSame(StudioJoinRequest::STATUS_PENDING, $data[0]->getJoinRequestStatus());
      $this->assertFalse($data[1]->isIsMember());
      $this->assertFalse($data[1]->isIsBanned());
      $this->assertNull($data[1]->getJoinRequestStatus());
    }
  }

  /**
   * @return iterable<string, array{?string, ?string, bool}>
   */
  public static function provideViewers(): iterable
  {
    yield 'guest' => [null, null, false];
    yield 'outsider' => [null, null, true];
    yield 'member' => [StudioUser::STATUS_ACTIVE, StudioUser::ROLE_MEMBER, true];
    yield 'admin' => [StudioUser::STATUS_ACTIVE, StudioUser::ROLE_ADMIN, true];
    yield 'banned admin' => [StudioUser::STATUS_BANNED, StudioUser::ROLE_ADMIN, true];
  }

  public function testDetailResponseStillLoadsCountsWhenNoBatchWasProvided(): void
  {
    $studio = new Studio()->setId('detail')->setName('Detail')->setDescription('Detail studio');
    $manager = $this->createMock(StudioManager::class);
    foreach (['countStudioUsers', 'countStudioProjects', 'countStudioActivities', 'countStudioComments'] as $method) {
      $manager->expects($this->once())->method($method)->willReturn(2);
    }
    $manager->expects($this->once())->method('getCoverVariants')->willReturn(null);

    $response = $this->responseManager($manager)->createStudioResponse($studio);
    $this->assertSame(2, $response->getMembersCount());
    $this->assertSame(2, $response->getProjectsCount());
    $this->assertSame(2, $response->getActivitiesCount());
    $this->assertSame(2, $response->getCommentsCount());
  }

  public function testProjectResponseIncludesViewsAndDownloads(): void
  {
    $project = $this->createStub(Project::class);
    $project->method('getName')->willReturn('Project');
    $project->method('getViews')->willReturn(20);
    $project->method('getDownloads')->willReturn(7);
    $studio_project = $this->createStub(StudioProject::class);
    $studio_project->method('getProject')->willReturn($project);
    $studio_project->method('getUser')->willReturn(new User());
    $studio_project->method('getCreatedOn')->willReturn(new \DateTime());

    $response = $this->responseManager($this->createStub(StudioManager::class))->createProjectResponse($studio_project);

    $this->assertSame(20, $response->getViews());
    $this->assertSame(7, $response->getDownloads());
  }

  public function testCreateProjectListResponseEncodesDateKeysetCursor(): void
  {
    $project = $this->createStub(Project::class);
    $project->method('getName')->willReturn('Project');
    $studio_project = $this->createStub(StudioProject::class);
    $studio_project->method('getId')->willReturn(42);
    $studio_project->method('getProject')->willReturn($project);
    $studio_project->method('getUser')->willReturn(new User());
    $studio_project->method('getCreatedOn')->willReturn(new \DateTime('2026-01-02 03:04:05', new \DateTimeZone('UTC')));

    $manager = $this->responseManager($this->createStub(StudioManager::class));

    $page = $manager->createProjectListResponse([$studio_project], true);
    $this->assertTrue($page->isHasMore());
    $this->assertSame(base64_encode('2026-01-02T03:04:05.000000+00:00|42'), $page->getNextCursor());

    $final_page = $manager->createProjectListResponse([$studio_project], false);
    $this->assertFalse($final_page->isHasMore());
    $this->assertNull($final_page->getNextCursor());

    $empty_page = $manager->createProjectListResponse([], false);
    $this->assertSame([], $empty_page->getData());
    $this->assertFalse($empty_page->isHasMore());
    $this->assertNull($empty_page->getNextCursor());
  }

  private function responseManager(StudioManager $manager): StudioResponseManager
  {
    return new StudioResponseManager(
      $this->createStub(TranslatorInterface::class),
      $this->createStub(SerializerInterface::class),
      $this->createStub(CacheItemPoolInterface::class),
      $this->createStub(UrlGeneratorInterface::class),
      $this->createStub(ParameterBagInterface::class),
      $manager,
      $this->createStub(ProjectManager::class),
      $this->createStub(UserAvatarService::class),
      $this->createStub(ElapsedTimeStringFormatter::class),
    );
  }
}
