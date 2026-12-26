<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Log;

use App\System\Log\IgnoreRetriedJobFailure;
use Bugsnag\BugsnagBundle\EventListener\BugsnagListener;
use Bugsnag\BugsnagBundle\Request\SymfonyResolver;
use Bugsnag\Client;
use Bugsnag\Report;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Takes the report that Bugsnag's own listener builds and runs it through the real client's middleware pipeline.
 *
 * @internal
 */
#[CoversClass(IgnoreRetriedJobFailure::class)]
class IgnoreRetriedJobFailureTest extends KernelTestCase
{
  public function testOnlyTheLastFailureOfAJobIsReported(): void
  {
    $this->assertFalse($this->isReported(true));
    $this->assertTrue($this->isReported(false));
  }

  private function isReported(bool $will_retry): bool
  {
    $client = self::getContainer()->get('bugsnag');
    $this->assertInstanceOf(Client::class, $client);

    $reported = false;
    $listening_client = $this->createMock(Client::class);
    $listening_client->method('getConfig')->willReturn($client->getConfig());
    $listening_client->expects($this->once())->method('notify')->willReturnCallback(
      static function (Report $report) use ($client, &$reported): void {
        $client->getPipeline()->execute($report, static function () use (&$reported): void {
          $reported = true;
        });
      }
    );

    $event = new WorkerMessageFailedEvent(new Envelope(new \stdClass()), 'scratch', new \RuntimeException('Scratch is down'));
    if ($will_retry) {
      $event->setForRetry();
    }

    new BugsnagListener($listening_client, new SymfonyResolver(), true)->onWorkerMessageFailed($event);

    return $reported;
  }
}
