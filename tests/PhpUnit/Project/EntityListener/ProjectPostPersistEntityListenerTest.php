<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\EntityListener;

use App\DB\Entity\Project\Project;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\System\StatisticRepository;
use App\Project\EntityListener\ProjectPostPersistEntityListener;
use App\User\Achievements\AchievementManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ProjectPostPersistEntityListener::class)]
final class ProjectPostPersistEntityListenerTest extends TestCase
{
  #[Group('unit')]
  public function testPostPersistHandlesNullUserAndStillIncrementsStatistics(): void
  {
    $project = new Project();

    $achievement_manager = $this->createMock(AchievementManager::class);
    $achievement_manager->expects($this->never())->method('unlockAchievementBronzeUser');

    $statistic_repository = $this->createMock(StatisticRepository::class);
    $statistic_repository->expects($this->once())->method('incrementProjects');

    $listener = new ProjectPostPersistEntityListener($achievement_manager, $statistic_repository);
    $listener->postPersist($project, new PostPersistEventArgs($project, $this->createStub(EntityManagerInterface::class)));
  }

  #[Group('unit')]
  public function testPostPersistAddsProjectAndUnlocksAchievementForUser(): void
  {
    $user = new User();
    $project = new Project();
    $project->setUser($user);

    $achievement_manager = $this->createMock(AchievementManager::class);
    $achievement_manager->expects($this->once())->method('unlockAchievementBronzeUser')->with($user);

    $statistic_repository = $this->createMock(StatisticRepository::class);
    $statistic_repository->expects($this->once())->method('incrementProjects');

    $listener = new ProjectPostPersistEntityListener($achievement_manager, $statistic_repository);
    $listener->postPersist($project, new PostPersistEventArgs($project, $this->createStub(EntityManagerInterface::class)));

    $this->assertTrue($user->getProjects()->contains($project));
  }
}
