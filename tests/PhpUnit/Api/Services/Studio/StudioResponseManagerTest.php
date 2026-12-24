<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Studio;

use App\Api\Services\Studio\StudioResponseManager;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\User\User;
use App\Project\ProjectManager;
use App\Studio\StudioManager;
use App\User\UserAvatarService;
use OpenAPI\Server\Service\SerializerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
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
final class StudioResponseManagerTest extends TestCase
{
  public function testStudioListUsesZeroForMissingBatchCounts(): void
  {
    $viewer = new User();
    $populated = new Studio()->setId('populated')->setName('Populated')->setDescription('');
    $empty = new Studio()->setId('empty')->setName('Empty')->setDescription('');
    $studio_manager = $this->createMock(StudioManager::class);
    $studio_manager->expects(self::once())->method('countStudioStatsBatch')->with(['populated', 'empty'], $viewer)->willReturn([
      'users' => ['populated' => 2],
      'projects' => ['populated' => 3],
      'activities' => ['populated' => 4],
      'comments' => ['populated' => 5],
    ]);
    $studio_manager->expects(self::never())->method('countStudioUsers');
    $studio_manager->expects(self::never())->method('countStudioProjects');
    $studio_manager->expects(self::never())->method('countStudioActivities');
    $studio_manager->expects(self::never())->method('countStudioComments');

    $response_manager = new StudioResponseManager(
      $this->createStub(TranslatorInterface::class),
      $this->createStub(SerializerInterface::class),
      $this->createStub(CacheItemPoolInterface::class),
      $this->createStub(UrlGeneratorInterface::class),
      $this->createStub(ParameterBagInterface::class),
      $studio_manager,
      $this->createStub(ProjectManager::class),
      $this->createStub(UserAvatarService::class),
    );

    [$first, $second] = $response_manager->createStudioResponses([$populated, $empty], $viewer);
    self::assertSame([2, 3, 4, 5], [$first->getMembersCount(), $first->getProjectsCount(), $first->getActivitiesCount(), $first->getCommentsCount()]);
    self::assertSame([0, 0, 0, 0], [$second->getMembersCount(), $second->getProjectsCount(), $second->getActivitiesCount(), $second->getCommentsCount()]);
  }
}
