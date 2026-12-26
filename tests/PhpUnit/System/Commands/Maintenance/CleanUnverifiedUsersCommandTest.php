<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Commands\Maintenance;

use App\DB\Entity\User\Comment\UserComment;
use App\DB\Entity\User\User;
use App\Studio\StudioManager;
use App\System\Commands\Maintenance\CleanUnverifiedUsersCommand;
use App\System\Testing\DataFixtures\ProjectDataFixtures;
use App\System\Testing\DataFixtures\UserDataFixtures;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[CoversClass(CleanUnverifiedUsersCommand::class)]
final class CleanUnverifiedUsersCommandTest extends KernelTestCase
{
  #[Group('unit')]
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

  public function testChangingTheEmailAddressDoesNotDeleteAnOldAccount(): void
  {
    $em = $this->entityManager();
    $user = $this->user('-5 years', verified: true);

    $user->setEmail('new-'.uniqid().'@example.org');
    $em->flush();
    $this->assertFalse($user->isVerified(), 'the new address is not verified yet');
    $user->setVerificationRequestedAt(null); // as if the mail could not be sent
    $em->flush();

    $this->clean();

    $user = $em->find(User::class, $user->getId());
    $this->assertInstanceOf(User::class, $user);

    $user->setUnverifiedSince(new \DateTime('-30 days +10 minutes'));
    $em->flush();
    $this->clean();

    $user = $em->find(User::class, $user->getId());
    $this->assertInstanceOf(User::class, $user, 'to the minute, whatever the time zone');

    $user->setUnverifiedSince(new \DateTime('-30 days -10 minutes'));
    $em->flush();
    $this->clean();

    $this->assertNull($em->find(User::class, $user->getId()), 'nothing in it, and the new address was never verified');
  }

  public function testDeletesOnlyAbandonedRegistrations(): void
  {
    $em = $this->entityManager();
    $abandoned = $this->user('-31 days');
    $mailed_back_then = $this->user('-31 days', verification_mail: '-31 days');
    $recent = $this->user('-29 days');
    $mailed_again = $this->user('-5 years', verification_mail: '-29 days');
    $verified = $this->user('-5 years', verified: true);

    // Only a verified account can add something, so these had a verified address before.
    $creator = $this->user('-5 years', verification_mail: '-31 days');
    $projects = self::getContainer()->get(ProjectDataFixtures::class);
    $this->assertInstanceOf(ProjectDataFixtures::class, $projects);
    $projects->insertProject(['name' => 'kept '.uniqid(), 'owned by' => $creator->getUsername()]);
    $commenter = $this->user('-5 years', verification_mail: '-31 days');
    $em->persist(new UserComment()->setUser($commenter)->setUsername('c')->setText('hi')->setUploadDate(new \DateTime()));
    $em->flush();
    $member = $this->user('-5 years', verification_mail: '-31 days');
    $studios = self::getContainer()->get(StudioManager::class);
    $this->assertInstanceOf(StudioManager::class, $studios);
    $studios->createStudio($member, 'studio '.uniqid(), 'test');

    $suspended = $this->user('-31 days');
    $suspended->setProfileHidden(true);
    $disabled = $this->user('-31 days');
    $disabled->setEnabled(false);
    $em->flush();

    $this->clean();

    $this->assertNull($em->find(User::class, $abandoned->getId()));
    $this->assertNull($em->find(User::class, $mailed_back_then->getId()));
    foreach (['registered 29 days ago' => $recent, 'mailed 29 days ago' => $mailed_again, 'verified' => $verified, 'has a project' => $creator, 'has a comment' => $commenter, 'is in a studio' => $member, 'suspended' => $suspended, 'disabled' => $disabled] as $case => $user) {
      $this->assertNotNull($em->find(User::class, $user->getId()), $case.': kept');
    }
  }

  private function entityManager(): EntityManagerInterface
  {
    $em = self::getContainer()->get(EntityManagerInterface::class);
    $this->assertInstanceOf(EntityManagerInterface::class, $em);

    return $em;
  }

  private function user(string $created, bool $verified = false, ?string $verification_mail = null): User
  {
    $users = self::getContainer()->get(UserDataFixtures::class);
    $this->assertInstanceOf(UserDataFixtures::class, $users);
    $user = $users->insertUser(['name' => 'unverified'.bin2hex(random_bytes(6))]);
    $user->setVerified($verified);
    $user->setCreatedAt(new \DateTime($created));
    $user->setVerificationRequestedAt(null === $verification_mail ? null : new \DateTime($verification_mail));
    $this->entityManager()->flush();

    return $user;
  }

  private function clean(): void
  {
    $em = $this->entityManager();
    $user_manager = self::getContainer()->get(UserManager::class);
    $this->assertInstanceOf(UserManager::class, $user_manager);
    $em->clear();
    $this->assertSame(Command::SUCCESS, new CommandTester(new CleanUnverifiedUsersCommand($em, $user_manager))->execute([]));
    $em->clear();
  }
}
