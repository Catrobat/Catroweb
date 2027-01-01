<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Moderation;

use App\DB\Entity\User\User;
use App\Moderation\SuspendedEmails;
use App\Utils\CanonicalFieldsUpdater;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(SuspendedEmails::class)]
final class SuspendedEmailsTest extends KernelTestCase
{
  private Connection $connection;

  private SuspendedEmails $emails;

  #[\Override]
  protected function setUp(): void
  {
    $connection = self::getContainer()->get(Connection::class);
    $this->assertInstanceOf(Connection::class, $connection);
    $this->connection = $connection;
    $this->connection->beginTransaction();
    $this->emails = new SuspendedEmails($connection, new CanonicalFieldsUpdater(), bin2hex(random_bytes(16)));
  }

  #[\Override]
  protected function tearDown(): void
  {
    $this->connection->rollBack();
    parent::tearDown();
  }

  public function testTheEmailOfASuspendedAccountIsRecognisedInAnySpelling(): void
  {
    $this->emails->remember($this->user());
    $this->emails->remember($this->user()); // a second account with the same email does not fail

    $this->assertTrue($this->emails->contains('BANNED@example.com '));
    $this->assertFalse($this->emails->contains('other@example.com'));
    $this->assertStringNotContainsString('banned', (string) json_encode($this->connection->fetchAllAssociative('SELECT * FROM suspended_email')));
  }

  #[DataProvider('provideAccountsThatLeaveNothingBehind')]
  public function testOtherAccountsLeaveNothingBehind(bool $suspended, bool $verified): void
  {
    $this->emails->remember($this->user($suspended, $verified));

    $this->assertFalse($this->emails->contains('banned@example.com'));
  }

  /**
   * @return iterable<string, array{bool, bool}>
   */
  public static function provideAccountsThatLeaveNothingBehind(): iterable
  {
    yield 'not suspended' => [false, true];
    yield 'suspended, but the email may be somebody else\'s' => [true, false];
  }

  public function testAnExpiredEntryIsIgnoredAndDeleted(): void
  {
    $this->emails->remember($this->user());
    $this->emails->deleteExpired();
    $this->assertTrue($this->emails->contains('banned@example.com'));

    $this->connection->executeStatement("UPDATE suspended_email SET expires_at = '2020-01-01 00:00:00'");
    $this->assertFalse($this->emails->contains('banned@example.com'));

    $this->emails->deleteExpired();
    $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM suspended_email'));
  }

  private function user(bool $suspended = true, bool $verified = true): User
  {
    $user = new User();
    $user->setEmail('Banned@example.com');
    $user->setProfileHidden($suspended);
    $user->setVerified($verified);

    return $user;
  }
}
