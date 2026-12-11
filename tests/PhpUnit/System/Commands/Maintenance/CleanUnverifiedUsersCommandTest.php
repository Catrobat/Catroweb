<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands\Maintenance;

use App\System\Commands\Maintenance\CleanUnverifiedUsersCommand;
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
#[CoversClass(CleanUnverifiedUsersCommand::class)]
#[Group('unit')]
final class CleanUnverifiedUsersCommandTest extends TestCase
{
  #[DataProvider('invalidDaysProvider')]
  public function testRejectsNonPositiveOrNonIntegerDays(string $days): void
  {
    $entityManager = $this->createMock(EntityManagerInterface::class);
    $entityManager->expects($this->never())->method('createQueryBuilder');

    $command = new CleanUnverifiedUsersCommand($entityManager, $this->createStub(UserManager::class));
    $tester = new CommandTester($command);

    $exitCode = $tester->execute(['--days' => $days]);

    $this->assertSame(Command::INVALID, $exitCode);
    $this->assertStringContainsString('Days must be a positive integer.', $tester->getDisplay());
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function invalidDaysProvider(): iterable
  {
    yield 'negative days' => ['-5'];
    yield 'zero days' => ['0'];
    yield 'non-numeric days' => ['abc'];
    yield 'trailing characters' => ['10abc'];
  }
}
