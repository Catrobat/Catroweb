<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands;

use App\DB\Entity\User\Achievements\UserAchievement;
use App\DB\Entity\User\User;
use App\System\Commands\DBUpdater\CronJobs\AchievementWorkflowCommand;
use App\System\Cron\CronTasks;
use App\User\Achievements\AchievementManager;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[CoversClass(AchievementWorkflowCommand::class)]
#[CoversClass(CronTasks::class)]
#[Group('unit')]
final class AchievementWorkflowCommandTest extends TestCase
{
  /**
   * @param non-empty-string $method
   */
  #[DataProvider('provideAchievements')]
  public function testUsesTheOriginalEligibilityAndSkipsAwardedAndMissingUsers(string $title, string $method, ?int $years): void
  {
    $awarded = new User();
    $awarded->setId('awarded');
    $eligible = new User();
    $eligible->setId('eligible');
    $users = $this->createMock(UserManager::class);
    $users->expects(null === $years ? $this->once() : $this->never())->method('getUserIDList')->willReturn(['awarded', 'missing', 'eligible']);
    $users->expects(null === $years ? $this->never() : $this->once())->method('getActiveUserIDList')->with($years)->willReturn(['awarded', 'missing', 'eligible']);
    $users->expects($this->exactly(2))->method('find')->willReturnMap([['missing', null], ['eligible', $eligible]]);
    $achievements = $this->createMock(AchievementManager::class);
    $achievements->expects($this->once())->method('findUserAchievementsOfAchievement')->with($title)->willReturn([new UserAchievement()->setUser($awarded)]);
    $achievements->expects($this->once())->method($method)->with($eligible);

    $tester = new CommandTester(new AchievementWorkflowCommand($users, $achievements, $this->createStub(EntityManagerInterface::class)));
    $this->assertSame(Command::SUCCESS, $tester->execute(['achievement' => $title]));

    $task = CronTasks::find('Add '.$title.' UserAchievements');
    $this->assertNotNull($task);
    $this->assertSame(['bin/console', 'catrobat:workflow:achievement', $title], $task->command);
  }

  /**
   * @return iterable<string, array{string, non-empty-string, ?int}>
   */
  public static function provideAchievements(): iterable
  {
    yield 'bronze' => ['bronze_user', 'unlockAchievementBronzeUser', null];
    yield 'silver' => ['silver_user', 'unlockAchievementSilverUser', 1];
    yield 'gold' => ['gold_user', 'unlockAchievementGoldUser', 4];
    yield 'diamond' => ['diamond_user', 'unlockAchievementDiamondUser', 7];
    yield 'profile' => ['perfect_profile', 'unlockAchievementPerfectProfile', null];
  }

  public function testRejectsUnsupportedAchievementsWithoutLoadingUsers(): void
  {
    $users = $this->createMock(UserManager::class);
    $users->expects($this->never())->method('getUserIDList');
    $users->expects($this->never())->method('getActiveUserIDList');
    $achievements = $this->createMock(AchievementManager::class);
    $achievements->expects($this->never())->method('findUserAchievementsOfAchievement');

    $tester = new CommandTester(new AchievementWorkflowCommand($users, $achievements, $this->createStub(EntityManagerInterface::class)));
    $this->assertSame(Command::INVALID, $tester->execute(['achievement' => 'unknown']));
  }

  public function testContinuesAfterAnUnlockFailure(): void
  {
    $first = new User();
    $first->setId('first');
    $second = new User();
    $second->setId('second');
    $users = $this->createMock(UserManager::class);
    $users->expects($this->once())->method('getUserIDList')->willReturn(['first', 'second']);
    $users->expects($this->exactly(2))->method('find')->willReturnMap([['first', $first], ['second', $second]]);
    $achievements = $this->createMock(AchievementManager::class);
    $achievements->expects($this->once())->method('findUserAchievementsOfAchievement')->willReturn([]);
    $achievements->expects($this->exactly(2))->method('unlockAchievementBronzeUser')->willReturnCallback(static function (User $user) use ($first): ?UserAchievement {
      if ($user === $first) {
        throw new \RuntimeException('Unlock failed');
      }

      return null;
    });

    $entityManager = $this->createStub(EntityManagerInterface::class);
    $entityManager->method('isOpen')->willReturn(true);
    $tester = new CommandTester(new AchievementWorkflowCommand($users, $achievements, $entityManager));
    $this->assertSame(Command::SUCCESS, $tester->execute(['achievement' => 'bronze_user']));
    $this->assertStringContainsString('Unlock failed', $tester->getDisplay());
  }

  public function testStopsWhenUnlockFailureClosesEntityManager(): void
  {
    $user = new User();
    $user->setId('first');
    $users = $this->createMock(UserManager::class);
    $users->method('getUserIDList')->willReturn(['first', 'second']);
    $users->expects($this->once())->method('find')->with('first')->willReturn($user);
    $achievements = $this->createStub(AchievementManager::class);
    $achievements->method('findUserAchievementsOfAchievement')->willReturn([]);
    $achievements->method('unlockAchievementBronzeUser')->willThrowException(new \RuntimeException('Database closed'));
    $entityManager = $this->createStub(EntityManagerInterface::class);
    $entityManager->method('isOpen')->willReturn(false);

    $tester = new CommandTester(new AchievementWorkflowCommand($users, $achievements, $entityManager));
    $this->assertSame(Command::FAILURE, $tester->execute(['achievement' => 'bronze_user']));
    $this->assertStringContainsString('Database closed', $tester->getDisplay());
  }
}
