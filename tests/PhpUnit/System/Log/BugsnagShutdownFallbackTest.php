<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Log;

use App\System\Log\BugsnagShutdownFallback;
use Bugsnag\Client;
use Bugsnag\Configuration;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(BugsnagShutdownFallback::class)]
#[Group('unit')]
final class BugsnagShutdownFallbackTest extends TestCase
{
  public function testFlushesReportOnShutdownWhenKernelTerminateNeverRuns(): void
  {
    $handler = new MockHandler([new Response(200)]);
    $client = $this->clientWithHandler($handler);
    $shutdowns = [];
    $fallback = $this->fallback($client, $shutdowns);

    $fallback->onKernelException();
    $fallback->onKernelException();
    $this->assertCount(1, $shutdowns);

    $client->notifyException(new \RuntimeException('error page also failed'));
    $this->assertSame(1, $handler->count(), 'report stays queued until shutdown');

    $shutdowns[0]();
    $this->assertSame(0, $handler->count(), 'shutdown callback flushed the report once');
  }

  public function testNormalExceptionWithKernelTerminateIsReportedExactlyOnce(): void
  {
    $handler = new MockHandler([new Response(200), new Response(200)]);
    $client = $this->clientWithHandler($handler);
    $shutdowns = [];
    $fallback = $this->fallback($client, $shutdowns);

    $fallback->onKernelException();
    $client->notifyException(new \RuntimeException('handled by error page'));

    // Simulates BugsnagShutdown on kernel.terminate.
    $client->flush();
    $this->assertSame(1, $handler->count(), 'exactly one request was sent by kernel.terminate');

    // Simulates PHP shutdown running afterwards.
    $shutdowns[0]();
    $this->assertSame(1, $handler->count(), 'shutdown callback does not send the report a second time');
  }

  /**
   * @param list<callable(): void> $shutdowns
   */
  private function fallback(Client $client, array &$shutdowns): BugsnagShutdownFallback
  {
    return new class($client, $shutdowns) extends BugsnagShutdownFallback {
      /** @param list<callable(): void> $shutdowns */
      public function __construct(Client $bugsnag, private array &$shutdowns)
      {
        parent::__construct($bugsnag);
      }

      #[\Override]
      protected function registerShutdown(callable $callback): void
      {
        $this->shutdowns[] = $callback;
      }
    };
  }

  private function clientWithHandler(MockHandler $handler): Client
  {
    $config = new Configuration('test-api-key');
    $config->setBatchSending(true);
    $guzzle = new GuzzleClient(['handler' => HandlerStack::create($handler)]);

    return new Client($config, null, $guzzle);
  }
}
