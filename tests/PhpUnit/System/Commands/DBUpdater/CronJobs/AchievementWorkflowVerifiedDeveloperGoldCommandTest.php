<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands\DBUpdater\CronJobs;

use App\DB\Entity\User\Achievements\Achievement;
use App\DB\Entity\User\Achievements\UserAchievement;
use App\DB\Entity\User\User;
use App\System\Commands\DBUpdater\CronJobs\AchievementWorkflow_VerifiedDeveloperGold_Command;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\Achievements\AchievementManager;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[CoversClass(AchievementWorkflow_VerifiedDeveloperGold_Command::class)]
final class AchievementWorkflowVerifiedDeveloperGoldCommandTest extends KernelTestCase
{
  public function testOnlyVerifiedUsersGetTheAccountVerificationAchievement(): void
  {
    $application = new Application(self::bootKernel());
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    new CommandTester($application->find('catrobat:update:achievements'))->execute([]);

    $verified = $users->insertUser(['name' => 'verified'.uniqid(), 'verified' => 'true']);
    $unverified = $users->insertUser(['name' => 'unverified'.uniqid(), 'verified' => 'false']);

    $command = new CommandTester($application->find('catrobat:workflow:achievement:verified_developer_gold'));
    $command->execute([]);
    $command->assertCommandIsSuccessful();

    $this->assertContains(Achievement::ACCOUNT_VERIFICATION, $this->unlockedAchievements($verified));
    $this->assertNotContains(Achievement::ACCOUNT_VERIFICATION, $this->unlockedAchievements($unverified));
  }

  /**
   * @return list<string>
   */
  private function unlockedAchievements(User $user): array
  {
    $achievement_manager = self::getContainer()->get(AchievementManager::class);
    $this->assertInstanceOf(AchievementManager::class, $achievement_manager);

    return array_values(array_map(
      static fn (UserAchievement $user_achievement): string => $user_achievement->getAchievement()->getInternalTitle(),
      $achievement_manager->findUserAchievements($user),
    ));
  }
}
