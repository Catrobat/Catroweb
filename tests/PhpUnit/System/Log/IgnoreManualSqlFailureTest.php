<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Log;

use App\System\Log\IgnoreManualSqlFailure;
use Bugsnag\BugsnagBundle\EventListener\BugsnagListener;
use Bugsnag\BugsnagBundle\Request\SymfonyResolver;
use Bugsnag\Client;
use Bugsnag\Report;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Takes the report that Bugsnag's own listener builds and runs it through the real client's middleware pipeline.
 *
 * @internal
 */
#[CoversClass(IgnoreManualSqlFailure::class)]
class IgnoreManualSqlFailureTest extends KernelTestCase
{
  public function testOnlyFailuresOfHandTypedSqlAreNotReported(): void
  {
    $this->assertFalse($this->isReported('dbal:run-sql'));
    $this->assertTrue($this->isReported('doctrine:migrations:migrate'));
  }

  private function isReported(string $command_name): bool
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

    // The real command: a renamed dbal:run-sql has to fail here.
    $command = new Application(self::bootKernel())->find($command_name);
    $event = new ConsoleErrorEvent(new ArrayInput([]), new NullOutput(), new \RuntimeException('Syntax error'), $command);

    new BugsnagListener($listening_client, new SymfonyResolver(), true)->onConsoleError($event);

    return $reported;
  }
}
