<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User\Achievements;

use App\DB\Entity\User\Achievements\Achievement;
use App\DB\Entity\User\Achievements\UserAchievement;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Translation\ProjectCustomTranslationRepository;
use App\DB\EntityRepository\User\Achievements\AchievementRepository;
use App\DB\EntityRepository\User\Achievements\UserAchievementRepository;
use App\Project\ProjectManager;
use App\User\Achievements\AchievementManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(AchievementManager::class)]
final class AchievementManagerTest extends TestCase
{
  public function testUnlockAchievementPerfectProfileAcceptsAvatarKey(): void
  {
    $achievement = new Achievement();
    $achievement->setId('ach-1');
    $achievement->setEnabled(true);

    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $user->method('getAvatarKey')->willReturn('avatar-key-123');
    $user->method('getAvatar')->willReturn(null);

    $achievement_repository = $this->createMock(AchievementRepository::class);
    $achievement_repository->expects($this->once())
      ->method('findAchievementByInternalTitle')
      ->with(Achievement::PERFECT_PROFILE)
      ->willReturn($achievement)
    ;

    $user_achievement_repository = $this->createMock(UserAchievementRepository::class);
    $user_achievement_repository->expects($this->once())
      ->method('count')
      ->with(['user' => 'user-1', 'achievement' => 'ach-1'])
      ->willReturn(0)
    ;

    $entity_manager = $this->createMock(EntityManagerInterface::class);
    $entity_manager->expects($this->once())->method('persist')->with($this->isInstanceOf(UserAchievement::class));
    $entity_manager->expects($this->once())->method('flush');

    $manager = new AchievementManager(
      $entity_manager,
      $achievement_repository,
      $user_achievement_repository,
      $this->createStub(ProjectManager::class),
      $this->createStub(ProjectCustomTranslationRepository::class),
    );

    $result = $manager->unlockAchievementPerfectProfile($user);
    $this->assertInstanceOf(UserAchievement::class, $result);
  }

  public function testUnlockAchievementPerfectProfileReturnsNullWithoutAvatar(): void
  {
    $user = new User();

    $achievement_repository = $this->createMock(AchievementRepository::class);
    $achievement_repository->expects($this->never())->method('findAchievementByInternalTitle');

    $manager = new AchievementManager(
      $this->createStub(EntityManagerInterface::class),
      $achievement_repository,
      $this->createStub(UserAchievementRepository::class),
      $this->createStub(ProjectManager::class),
      $this->createStub(ProjectCustomTranslationRepository::class),
    );

    $this->assertNull($manager->unlockAchievementPerfectProfile($user));
  }
}
