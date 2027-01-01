<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\EntityListener;

use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\Tag;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\TagRepository;
use App\DB\EntityRepository\Translation\ProjectMachineTranslationRepository;
use App\Project\EntityListener\ProjectPostUpdateEntityListener;
use App\User\Achievements\AchievementManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ProjectPostUpdateEntityListener::class)]
final class ProjectPostUpdateEntityListenerTest extends TestCase
{
  #[Group('unit')]
  public function testPostUpdateSkipsAchievementAndStillInvalidatesTranslationCacheWhenUserIsNull(): void
  {
    $project = $this->createStub(Project::class);
    $project->method('getUser')->willReturn(null);
    $project->method('shouldInvalidateTranslationCache')->willReturn(true);

    $achievement_manager = $this->createMock(AchievementManager::class);
    $achievement_manager->expects($this->never())->method('unlockAchievementCodingJam092021');

    $translation_repository = $this->createMock(ProjectMachineTranslationRepository::class);
    $translation_repository->expects($this->once())->method('invalidateCachedTranslation')->with($project);

    $listener = new ProjectPostUpdateEntityListener(
      $achievement_manager,
      $this->createStub(TagRepository::class),
      $translation_repository,
    );
    $listener->postUpdate($project, new PostUpdateEventArgs($project, $this->createStub(EntityManagerInterface::class)));
  }

  #[Group('unit')]
  public function testPostUpdateSkipsMissingFestivalTagAndStillUnlocksAchievement(): void
  {
    $user = new User();
    $project = new Project();
    $project->setUser($user);
    $project->setDescription('Made for #catrobatfestival2021');

    $tag_repository = $this->createStub(TagRepository::class);
    $tag_repository->method('findOneBy')->willReturn(null);

    $achievement_manager = $this->createMock(AchievementManager::class);
    $achievement_manager->expects($this->once())->method('unlockAchievementCodingJam092021')->with($user);

    $translation_repository = $this->createMock(ProjectMachineTranslationRepository::class);
    $translation_repository->expects($this->once())->method('invalidateCachedTranslation')->with($project);

    $listener = new ProjectPostUpdateEntityListener(
      $achievement_manager,
      $tag_repository,
      $translation_repository,
    );
    $listener->postUpdate($project, new PostUpdateEventArgs($project, $this->createStub(EntityManagerInterface::class)));

    $this->assertCount(0, $project->getTags());
  }

  #[Group('unit')]
  public function testPostUpdateAddsFestivalTagWhenPresent(): void
  {
    $user = new User();
    $project = new Project();
    $project->setUser($user);
    $project->setDescription('Entry #catrobatfestival2021');
    $tag = new Tag();

    $tag_repository = $this->createStub(TagRepository::class);
    $tag_repository->method('findOneBy')->willReturn($tag);

    $achievement_manager = $this->createMock(AchievementManager::class);
    $achievement_manager->expects($this->once())->method('unlockAchievementCodingJam092021')->with($user);

    $listener = new ProjectPostUpdateEntityListener(
      $achievement_manager,
      $tag_repository,
      $this->createStub(ProjectMachineTranslationRepository::class),
    );
    $listener->postUpdate($project, new PostUpdateEventArgs($project, $this->createStub(EntityManagerInterface::class)));

    $this->assertTrue($project->getTags()->contains($tag));
  }
}
