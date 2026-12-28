<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\BackgroundJob;

use App\System\BackgroundJob\QueueStats;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * @internal
 */
#[CoversClass(QueueStats::class)]
final class QueueStatsTest extends KernelTestCase
{
  /** Messenger writes available_at in UTC, while the database's clock runs in its own time zone. */
  #[TestWith(['+02:00'])]
  #[TestWith(['-05:00'])]
  public function testOnlyDueJobsWaitWhateverTheDatabaseTimeZoneIs(string $time_zone): void
  {
    $connection = self::getContainer()->get(Connection::class);
    $this->assertInstanceOf(Connection::class, $connection);

    try {
      $connection->executeStatement('SET time_zone = ?', [$time_zone]);
      // Tests run every job synchronously, so there is no queue table. A temporary one goes with the connection.
      $connection->executeStatement(
        'CREATE TEMPORARY TABLE messenger_messages
         (queue_name VARCHAR(190) NOT NULL, available_at DATETIME NOT NULL, delivered_at DATETIME DEFAULT NULL)'
      );

      $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
      foreach (['-1 minute', '+30 minutes'] as $available_at) {
        $connection->insert('messenger_messages', [
          'queue_name' => 'default',
          'available_at' => $now->modify($available_at)->format('Y-m-d H:i:s'),
        ]);
      }

      $stats = (new QueueStats($connection, $this->createStub(TransportInterface::class)))->pending();

      $this->assertSame(1, $stats['default']['waiting']);
      $this->assertEqualsWithDelta(60, $stats['default']['oldest_waiting_seconds'], 30);
    } finally {
      $connection->close();
    }
  }
}
