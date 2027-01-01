<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands\Maintenance;

use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\Notifications\RemixNotification;
use App\DB\Entity\User\User;
use App\Studio\StudioManager;
use App\System\Commands\Maintenance\CleanInactiveUsersCommand;
use App\System\Mail\EmailBudgetManager;
use App\System\Mail\MailerAdapter;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\UserManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(CleanInactiveUsersCommand::class)]
final class CleanInactiveUsersCommandTest extends KernelTestCase
{
  private EntityManagerInterface $em;

  private UserDataFixtures $users;

  /** @var list<string> addresses a warning went out to */
  private array $mailed = [];

  #[\Override]
  protected function setUp(): void
  {
    self::bootKernel();
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);
    $this->em = $em;
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $this->users = $users;
  }

  public function testWarnsIdleAccountsThenDeletesThoseThatStayedAway(): void
  {
    $idle = $this->user('-3 years', null);
    $active = $this->user('-3 years', '-1 day');
    // Its id sorts first and a remix notice of another user names it (restricting foreign key): the run must go on.
    $blocked = $this->user('-3 years', '-3 years', '-31 days', [], '00000000-0000-4000-8000-'.substr(bin2hex(random_bytes(6)), 0, 12));
    $due = $this->user('-3 years', '-3 years', '-31 days');
    $recently_warned = $this->user('-3 years', '-3 years', '-10 days');
    $returned = $this->user('-3 years', '-1 day', '-31 days');
    $staff = $this->user('-3 years', null, null, ['ROLE_MODERATOR']);
    $creator = $this->user('-3 years', null);
    $scratch = $this->user('-3 years', null);
    $commenter = $this->user('-3 years', null);
    $member = $this->user('-3 years', null);

    $projects = self::getContainer()->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);
    $projects->insertProject(['name' => 'kept '.uniqid(), 'owned by' => $this->find($creator)->getUsername()]);
    $connection = $this->em->getConnection();
    $connection->executeStatement('UPDATE fos_user SET scratch_user_id = ? WHERE id = ?', [random_int(1, 2_000_000_000), $scratch]);
    $comment = new UserComment()->setUser($this->find($commenter))->setUsername('c')->setText('hi')->setUploadDate(new \DateTime());
    $this->em->persist($comment);
    $this->em->persist(new RemixNotification($this->find($active), $this->find($blocked), null, null));
    $this->em->flush();
    $studios = self::getContainer()->get(StudioManager::class);
    $this->assertInstanceOf(StudioManager::class, $studios);
    $studios->createStudio($this->find($member), 'idle studio '.uniqid(), 'test');
    $this->em->clear();

    $dry = new CommandTester($this->command());
    $dry->execute(['--dry-run' => true]);
    $this->assertStringContainsString('accounts would be deleted', $dry->getDisplay());
    $this->assertSame([], $this->mailed);

    $run = new CommandTester($this->command());
    $this->assertSame(0, $run->execute([]));
    $this->assertStringContainsString('(1 failed)', $run->getDisplay());
    $this->em->clear();

    $this->assertNotNull($this->em->find(User::class, $idle)?->getInactivityWarnedAt());
    $this->assertSame([$idle.'@example.org'], array_values(array_intersect($this->mailed, array_map(static fn (string $id): string => $id.'@example.org', [$idle, $active, $returned, $staff, $creator, $scratch, $commenter, $member]))));
    $this->assertNull($this->em->find(User::class, $due));
    $this->assertNotNull($this->em->find(User::class, $blocked), 'skipped, not fatal');
    $this->assertNotNull($this->em->find(User::class, $recently_warned)?->getInactivityWarnedAt(), 'warned 10 days ago: neither deleted nor reset');
    $this->assertNull($this->em->find(User::class, $returned)?->getInactivityWarnedAt(), 'a login after the warning cancels it');
  }

  public function testNeitherWarnsNorDeletesSuspendedOrDisabledAccounts(): void
  {
    $kept = [];
    foreach (['profile_hidden = 1', 'enabled = 0'] as $state) {
      foreach ([null, '-31 days'] as $warned) {
        $id = $this->user('-3 years', '-3 years', $warned);
        $this->em->getConnection()->executeStatement('UPDATE fos_user SET '.$state.' WHERE id = ?', [$id]);
        $kept[$state.' warned '.($warned ?? 'never')] = $id;
      }
    }

    new CommandTester($this->command())->execute([]);
    $this->em->clear();

    foreach ($kept as $case => $id) {
      $this->assertNotNull($this->em->find(User::class, $id), $case);
      $this->assertNotContains($id.'@example.org', $this->mailed, $case);
    }
  }

  public function testStopsWhenTheMailBudgetRunsOutAndRecordsOnlyDeliveredWarnings(): void
  {
    $first = $this->user('-3 years', null, null, [], '00000001-0000-4000-8000-'.substr(bin2hex(random_bytes(6)), 0, 12));
    $undelivered = $this->user('-3 years', null, null, [], '00000002-0000-4000-8000-'.substr(bin2hex(random_bytes(6)), 0, 12));
    $over_budget = $this->user('-3 years', null, null, [], '00000003-0000-4000-8000-'.substr(bin2hex(random_bytes(6)), 0, 12));

    // Room for exactly two mails; the provider refuses the second.
    new CommandTester($this->command(bulk_room: 2, refuse: $undelivered.'@example.org'))->execute([]);
    $this->em->clear();

    $this->assertNotNull($this->em->find(User::class, $first)?->getInactivityWarnedAt());
    $this->assertNull($this->em->find(User::class, $undelivered)?->getInactivityWarnedAt(), 'not delivered: not recorded');
    $this->assertNull($this->em->find(User::class, $over_budget)?->getInactivityWarnedAt());
    $this->assertNotContains($over_budget.'@example.org', $this->mailed);
  }

  public function testSkipsInvalidAndEmptyAddressesWithoutCountingAsProviderFailures(): void
  {
    $suffix = substr(bin2hex(random_bytes(6)), 0, 12);
    $bad_addresses = ['', 'a..b@example.com', 'invalid-address', 'no-domain@', 'user@localhost', 'two@@example.com'];
    $bad_ids = [];
    foreach ($bad_addresses as $index => $bad_email) {
      $id = sprintf('0000000%d-0000-4000-8000-%s', $index + 1, $suffix);
      $this->user('-3 years', null, null, [], $id);
      $this->em->getConnection()->executeStatement('UPDATE fos_user SET email = ? WHERE id = ?', [$bad_email, $id]);
      $bad_ids[] = $id;
    }

    $valid_id = sprintf('0000000%d-0000-4000-8000-%s', count($bad_addresses) + 1, $suffix);
    $this->user('-3 years', null, null, [], $valid_id);
    $this->em->clear();

    $tester = new CommandTester($this->command());
    $this->assertSame(0, $tester->execute([]));
    $this->em->clear();

    foreach ($bad_ids as $id) {
      $this->assertNull($this->em->find(User::class, $id)?->getInactivityWarnedAt());
    }
    $this->assertNotNull($this->em->find(User::class, $valid_id)?->getInactivityWarnedAt());
    $this->assertContains($valid_id.'@example.org', $this->mailed);
    foreach ($bad_addresses as $bad_email) {
      $this->assertNotContains($bad_email, $this->mailed);
    }
  }

  public function testRecoversFreshEntityManagerAfterClosedManagerReset(): void
  {
    $isOpen = true;
    $user1 = $this->createStub(User::class);
    $user2 = $this->createStub(User::class);

    $connection = $this->createStub(Connection::class);
    $connection->method('fetchFirstColumn')->willReturnOnConsecutiveCalls([], ['due-1', 'due-2'], []);

    $closedEm = $this->createMock(EntityManagerInterface::class);
    $closedEm->method('getConnection')->willReturn($connection);
    $closedEm->method('isOpen')->willReturnCallback(static function () use (&$isOpen): bool {
      return $isOpen;
    });
    $closedEm->method('find')->willReturn($user1);
    $closedEm->expects($this->never())->method('clear');

    $freshEm = $this->createMock(EntityManagerInterface::class);
    $freshEm->method('isOpen')->willReturn(true);
    $freshEm->expects($this->once())->method('find')->with(User::class, 'due-2')->willReturn($user2);
    $freshEm->expects($this->atLeastOnce())->method('clear');

    $userManager = $this->createMock(UserManager::class);
    $userManager->expects($this->exactly(2))->method('delete')->willReturnCallback(static function (User $user) use ($user1, &$isOpen): void {
      if ($user === $user1) {
        $isOpen = false;

        throw new \RuntimeException('Simulated foreign key violation');
      }
    });

    $doctrine = $this->createMock(ManagerRegistry::class);
    $doctrine->expects($this->once())->method('resetManager');
    $doctrine->method('getManager')->willReturn($freshEm);

    $command = new CleanInactiveUsersCommand(
      $closedEm,
      $userManager,
      $this->createStub(MailerAdapter::class),
      $this->createStub(TranslatorInterface::class),
      new NullLogger(),
      $this->createStub(EmailBudgetManager::class),
      $doctrine,
      new InMemoryTransport(),
    );

    $tester = new CommandTester($command);
    $this->assertSame(0, $tester->execute([]));
    $this->assertStringContainsString('Deleted 1 inactive accounts (1 failed)', $tester->getDisplay());
  }

  private function command(int $bulk_room = PHP_INT_MAX, string $refuse = ''): CleanInactiveUsersCommand
  {
    $mailer = $this->createStub(MailerAdapter::class);
    $mailer->method('sendNow')->willReturnCallback(function (string $to) use ($refuse): bool {
      $this->mailed[] = $to;

      return $to !== $refuse;
    });
    $budget = $this->createStub(EmailBudgetManager::class);
    $budget->method('canSendBulk')->willReturnCallback(fn (): bool => count($this->mailed) < $bulk_room);
    $container = self::getContainer();
    $user_manager = $container->get(UserManager::class);
    $this->assertInstanceOf(UserManager::class, $user_manager);
    $translator = $container->get(TranslatorInterface::class);
    $this->assertInstanceOf(TranslatorInterface::class, $translator);
    $doctrine = $container->get(ManagerRegistry::class);
    $this->assertInstanceOf(ManagerRegistry::class, $doctrine);

    return new CleanInactiveUsersCommand($this->em, $user_manager, $mailer, $translator, new NullLogger(), $budget, $doctrine, new InMemoryTransport());
  }

  private function find(string $id): User
  {
    $user = $this->em->find(User::class, $id);
    $this->assertInstanceOf(User::class, $user);

    return $user;
  }

  /** @param list<string> $roles */
  private function user(string $created, ?string $last_login, ?string $warned = null, array $roles = [], ?string $id = null): string
  {
    $name = 'idle'.uniqid();
    $user = $this->users->insertUser(['name' => $name] + (null === $id ? [] : ['id' => $id]));
    $user->setRoles($roles);
    $this->em->flush();
    $id = (string) $user->getId();
    $at = static fn (?string $modify): ?string => null === $modify ? null : new \DateTime($modify)->format('Y-m-d H:i:s');
    $this->em->getConnection()->executeStatement(
      'UPDATE fos_user SET created_at = ?, last_login = ?, inactivity_warned_at = ?, email = ? WHERE id = ?',
      [$at($created), $at($last_login), $at($warned), $id.'@example.org', $id],
    );
    $this->em->clear();

    return $id;
  }
}
