<?php

declare(strict_types=1);

namespace Tests\PhpUnit\System\Log;

use App\System\Log\ExceptionReporter;
use Bugsnag\Client;
use Bugsnag\Report;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use OpenAPI\Server\Controller\Controller;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Goes through the base class of the generated API controllers and the real container, so it also proves that they
 * can fetch the reporter.
 *
 * @internal
 */
#[CoversClass(ExceptionReporter::class)]
class ExceptionReporterTest extends KernelTestCase
{
  private TestHandler $log;

  /** @var list<Report> */
  private array $reports = [];

  private bool $bugsnag_fails = false;

  #[\Override]
  protected function setUp(): void
  {
    $logger = self::getContainer()->get(LoggerInterface::class);
    $this->assertInstanceOf(Logger::class, $logger);
    $this->log = new TestHandler(Level::Warning);
    $logger->pushHandler($this->log);

    $bugsnag = self::getContainer()->get('bugsnag');
    $this->assertInstanceOf(Client::class, $bugsnag);
    // Returning false keeps the report from being sent.
    $bugsnag->registerCallback(function (Report $report): bool {
      if ($this->bugsnag_fails) {
        throw new \LogicException('callback failed');
      }
      $this->reports[] = $report;

      return false;
    });
  }

  public function testExceptionCaughtByAnApiControllerIsLoggedAndReportedOnce(): void
  {
    $exception = new \Error('Class not found');

    $response = $this->respondToCaught($exception);

    $this->assertSame(500, $response->getStatusCode());
    $this->assertSame(
      ['message' => 'An unsuspected error occurred.', 'statusCode' => 500],
      json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)
    );

    $records = $this->log->getRecords();
    $this->assertCount(1, $records);
    $this->assertSame($exception, $records[0]->context['exception']);

    $this->assertCount(1, $this->reports);
    $this->assertSame($exception, $this->reports[0]->getOriginalError());
    $this->assertSame('error', $this->reports[0]->getSeverity());
  }

  public function testClientErrorIsLoggedAsAWarningButNotReported(): void
  {
    $exception = new UnauthorizedHttpException('');

    $this->respondToCaught($exception);

    $records = $this->log->getRecords();
    $this->assertCount(1, $records);
    $this->assertSame(Level::Warning, $records[0]->level);
    $this->assertSame($exception, $records[0]->context['exception']);
    $this->assertSame([], $this->reports);
  }

  public function testFailingBugsnagCallbackDoesNotReplaceTheResponse(): void
  {
    $this->bugsnag_fails = true;

    $response = $this->respondToCaught(new \Error('Class not found'));

    $this->assertSame(500, $response->getStatusCode());
    $this->assertSame(['Class not found', 'callback failed'], array_map(
      static fn (LogRecord $record): string => $record->context['error'],
      $this->log->getRecords()
    ));
  }

  /** The same call the generated actions make in their catch block. */
  private function respondToCaught(\Throwable $exception): Response
  {
    $kernel = self::$kernel;
    $this->assertNotNull($kernel);
    $controller = new Controller();
    $controller->setContainer($kernel->getContainer());

    return $controller->createErrorResponse(new HttpException(500, 'An unsuspected error occurred.', $exception));
  }
}
