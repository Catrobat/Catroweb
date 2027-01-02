<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User\EntityListener;

use App\DB\Entity\User\User;
use App\Security\Authentication\VerifyEmail;
use App\User\Achievements\AchievementManager;
use App\User\EntityListener\UserPostUpdateEntityListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(UserPostUpdateEntityListener::class)]
final class UserPostUpdateEntityListenerTest extends TestCase
{
  #[Group('unit')]
  #[DataProvider('provideAchievementUnlockMethods')]
  public function testEmailChangeResetsVerificationEvenWhenAchievementFlushClearsChangeSet(string $unlock_method): void
  {
    $user = new User();
    $user->setEmail('new@example.com');
    $user->setVerified(true);

    $changes = [
      'email' => ['old@example.com', 'new@example.com'],
      'avatar_key' => [null, 'avatar-1'],
    ];

    $unit_of_work = $this->createStub(UnitOfWork::class);
    $unit_of_work->method('getEntityChangeSet')->willReturnCallback(static function () use (&$changes): array {
      return $changes;
    });

    $entity_manager = $this->createMock(EntityManagerInterface::class);
    $entity_manager->method('getUnitOfWork')->willReturn($unit_of_work);
    $entity_manager->expects($this->once())->method('persist')->with($user);

    $verify_email = $this->createMock(VerifyEmail::class);
    $verify_email->expects($this->once())->method('init')->with($user)->willReturnSelf();
    $verify_email->expects($this->once())->method('send')->willReturn(true);

    $achievement_manager = $this->createStub(AchievementManager::class);
    $listener = new UserPostUpdateEntityListener($achievement_manager, $verify_email);

    // Simulate AchievementManager::unlockAchievement() flushing and clearing Doctrine's change set.
    $achievement_manager->method($unlock_method)->willReturnCallback(static function () use (&$changes): null {
      $changes = [];

      return null;
    });

    // Simulate Doctrine firing a re-entrant postUpdate for verified/unverified_since during flush().
    $entity_manager->expects($this->once())->method('flush')->willReturnCallback(
      static function () use (&$changes, $listener, $user, $entity_manager): void {
        $changes = ['verified' => [true, false]];
        $listener->postUpdate($user, new PostUpdateEventArgs($user, $entity_manager));
      }
    );

    $listener->postUpdate($user, new PostUpdateEventArgs($user, $entity_manager));

    $this->assertFalse($user->isVerified());
    $this->assertInstanceOf(\DateTimeInterface::class, $user->getUnverifiedSince());
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function provideAchievementUnlockMethods(): iterable
  {
    yield 'perfect profile' => ['unlockAchievementPerfectProfile'];
    yield 'bronze user' => ['unlockAchievementBronzeUser'];
  }

  #[Group('unit')]
  public function testVerifiedUserChangingOnlyEmailCaseKeepsAccountVerified(): void
  {
    $user = new User();
    $user->setEmail('user@example.com');
    $user->setVerified(true);

    $unit_of_work = $this->createStub(UnitOfWork::class);
    $unit_of_work->method('getEntityChangeSet')->willReturn([
      'email' => ['User@Example.com', 'user@example.com'],
    ]);

    $entity_manager = $this->createMock(EntityManagerInterface::class);
    $entity_manager->method('getUnitOfWork')->willReturn($unit_of_work);
    $entity_manager->expects($this->never())->method('persist');
    $entity_manager->expects($this->never())->method('flush');

    $verify_email = $this->createMock(VerifyEmail::class);
    $verify_email->expects($this->never())->method('init');

    $listener = new UserPostUpdateEntityListener($this->createStub(AchievementManager::class), $verify_email);
    $listener->postUpdate($user, new PostUpdateEventArgs($user, $entity_manager));

    $this->assertTrue($user->isVerified());
  }

  #[Group('unit')]
  public function testUnverifiedUserChangingOnlyEmailCaseStillSendsVerificationEmail(): void
  {
    $user = new User();
    $user->setEmail('user@example.com');
    $user->setVerified(false);

    $unit_of_work = $this->createStub(UnitOfWork::class);
    $unit_of_work->method('getEntityChangeSet')->willReturn([
      'email' => ['User@Example.com', 'user@example.com'],
    ]);

    $entity_manager = $this->createMock(EntityManagerInterface::class);
    $entity_manager->method('getUnitOfWork')->willReturn($unit_of_work);
    $entity_manager->expects($this->once())->method('persist')->with($user);
    $entity_manager->expects($this->once())->method('flush');

    $verify_email = $this->createMock(VerifyEmail::class);
    $verify_email->expects($this->once())->method('init')->with($user)->willReturnSelf();
    $verify_email->expects($this->once())->method('send')->willReturn(true);

    $listener = new UserPostUpdateEntityListener($this->createStub(AchievementManager::class), $verify_email);
    $listener->postUpdate($user, new PostUpdateEventArgs($user, $entity_manager));

    $this->assertFalse($user->isVerified());
    $this->assertInstanceOf(\DateTimeInterface::class, $user->getUnverifiedSince());
  }
}
