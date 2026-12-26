<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands\Maintenance;

use App\DB\Entity\User\ConsentLog;
use App\DB\Entity\User\User;
use App\System\Commands\Maintenance\UpdateAgeRestrictionsCommand;
use App\System\Testing\DataFixtures\UserDataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[CoversClass(UpdateAgeRestrictionsCommand::class)]
final class UpdateAgeRestrictionsCommandTest extends KernelTestCase
{
  #[DataProvider('consentStatusProvider')]
  public function testConsentEndsOnThe14thBirthday(string $status): void
  {
    $user = $this->user(self::birthday(14), $status, 'parent@example.org');

    $this->executeCommand();

    $user = $this->reload($user);
    $this->assertSame('not_required', $user->getConsentStatus());
    $this->assertNull($user->getParentEmail(), 'the parent portal finds the account by this address');
    $this->assertSame(1, $this->logCount($user, UpdateAgeRestrictionsCommand::LOG_ACTION));
  }

  #[DataProvider('consentStatusProvider')]
  public function testConsentStaysUntilTheBirthday(string $status): void
  {
    $user = $this->user(self::birthday(14, 1), $status, 'parent@example.org');

    $this->executeCommand();

    $user = $this->reload($user);
    $this->assertSame($status, $user->getConsentStatus());
    $this->assertSame('parent@example.org', $user->getParentEmail());
    $this->assertSame(0, $this->logCount($user, UpdateAgeRestrictionsCommand::LOG_ACTION));
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function consentStatusProvider(): iterable
  {
    yield 'parent never answered' => ['pending'];
    yield 'parent granted' => ['granted'];
    yield 'parent revoked' => ['revoked'];
  }

  public function testMinorFlagEndsOnThe14thBirthdayAndNotBefore(): void
  {
    $grown_up = $this->user(self::birthday(14), 'not_required', null, true);
    $still_minor = $this->user(self::birthday(14, 1), 'not_required', null, true);

    $this->executeCommand();

    $this->assertFalse($this->reload($grown_up)->isMinor());
    $this->assertTrue($this->reload($still_minor)->isMinor());
  }

  public function testAnAdultKeepsNothingFromChildhood(): void
  {
    $user = $this->user(self::birthday(20), 'pending', 'parent@example.org', true);

    $this->executeCommand();

    $user = $this->reload($user);
    $this->assertFalse($user->isMinor());
    $this->assertSame('not_required', $user->getConsentStatus());
    $this->assertNull($user->getParentEmail());
  }

  public function testAThirteenYearOldKeepsTheMinorFlagAndTheirParent(): void
  {
    $user = $this->user(self::birthday(14, 1), 'pending', 'parent@example.org', true);

    $this->executeCommand();

    $user = $this->reload($user);
    $this->assertTrue($user->isMinor());
    $this->assertSame('pending', $user->getConsentStatus());
    $this->assertSame('parent@example.org', $user->getParentEmail());
  }

  public function testUsersWithoutDateOfBirthAndSettledUsersAreLeftAlone(): void
  {
    $without_dob = $this->user(self::birthday(30), 'pending', 'parent@example.org', true);
    $without_dob->setDateOfBirth(null);
    $settled = $this->user(self::birthday(30), 'not_required', null, false);
    $this->entityManager()->flush();

    $this->executeCommand();

    $without_dob = $this->reload($without_dob);
    $this->assertTrue($without_dob->isMinor());
    $this->assertSame('pending', $without_dob->getConsentStatus());
    $this->assertSame(0, $this->logCount($this->reload($settled), UpdateAgeRestrictionsCommand::LOG_ACTION));
  }

  public function testDryRunChangesNothing(): void
  {
    $user = $this->user(self::birthday(20), 'pending', 'parent@example.org', true);
    $this->entityManager()->clear();

    $tester = new CommandTester(new UpdateAgeRestrictionsCommand($this->entityManager()));
    $this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
    $this->assertStringContainsString('Dry run', $tester->getDisplay());
    $this->entityManager()->clear();

    $user = $this->reload($user);
    $this->assertTrue($user->isMinor());
    $this->assertSame('pending', $user->getConsentStatus());
  }

  public function testASecondRunChangesNothingMore(): void
  {
    $user = $this->user(self::birthday(20), 'pending', 'parent@example.org', true);

    $this->executeCommand();
    $this->executeCommand();

    $this->assertSame(1, $this->logCount($this->reload($user), UpdateAgeRestrictionsCommand::LOG_ACTION));
  }

  /** The date of birth of someone who turns $years today, or $days_left days later. */
  private static function birthday(int $years, int $days_left = 0): string
  {
    $today = new \DateTimeImmutable('today');

    return $today->modify("-{$years} years")->modify("+{$days_left} days")->format('Y-m-d');
  }

  private function entityManager(): EntityManagerInterface
  {
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);

    return $em;
  }

  private function user(string $date_of_birth, string $consent_status, ?string $parent_email, bool $minor = false): User
  {
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $user = $users->insertUser(['name' => 'age'.bin2hex(random_bytes(6))]);
    $user->setDateOfBirth(new \DateTime($date_of_birth));
    $user->setConsentStatus($consent_status);
    $user->setParentEmail($parent_email);
    $user->setMinor($minor);
    $this->entityManager()->flush();

    return $user;
  }

  private function executeCommand(): void
  {
    $em = $this->entityManager();
    $em->clear();
    $this->assertSame(Command::SUCCESS, new CommandTester(new UpdateAgeRestrictionsCommand($em))->execute([]));
    $em->clear();
  }

  private function reload(User $user): User
  {
    $reloaded = $this->entityManager()->find(User::class, $user->getId());
    $this->assertInstanceOf(User::class, $reloaded);

    return $reloaded;
  }

  private function logCount(User $user, string $action): int
  {
    return (int) $this->entityManager()->createQueryBuilder()
      ->select('COUNT(l.id)')
      ->from(ConsentLog::class, 'l')
      ->where('l.user = :user')
      ->andWhere('l.action = :action')
      ->setParameter('user', $user)
      ->setParameter('action', $action)
      ->getQuery()
      ->getSingleScalarResult()
    ;
  }
}
