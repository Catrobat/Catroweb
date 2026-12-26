<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Utils;

use App\System\Log\ExceptionReporter;
use App\Utils\OutageTolerantObjectPersister;
use Bugsnag\Client;
use Bugsnag\Report;
use Elastic\Elasticsearch\Exception\ClientResponseException;
use Elastic\Elasticsearch\Exception\ServerResponseException;
use Elastic\Transport\Exception\NoNodeAvailableException;
use Elastica\Bulk\Action;
use Elastica\Bulk\Response as BulkResponse;
use Elastica\Bulk\ResponseSet;
use Elastica\Exception\Bulk\ResponseException as BulkResponseException;
use Elastica\Exception\BulkException;
use Elastica\Response;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Log\NullLogger;

/**
 * @internal
 */
#[CoversClass(OutageTolerantObjectPersister::class)]
final class OutageTolerantObjectPersisterTest extends TestCase
{
  private Stub&ObjectPersisterInterface $inner;

  private TestHandler $log;

  /** @var list<Report> */
  private array $reports = [];

  private ExceptionReporter $reporter;

  #[\Override]
  protected function setUp(): void
  {
    $this->inner = $this->createStub(ObjectPersisterInterface::class);
    $this->log = new TestHandler();

    $bugsnag = Client::make('0123456789abcdef0123456789abcdef');
    // Returning false keeps the report from being sent.
    $bugsnag->registerCallback(function (Report $report): bool {
      $this->reports[] = $report;

      return false;
    });
    $this->reporter = new ExceptionReporter(new NullLogger(), $bugsnag);
  }

  private function persister(ObjectPersisterInterface $inner): OutageTolerantObjectPersister
  {
    return new OutageTolerantObjectPersister($inner, new Logger('test', [$this->log]), $this->reporter);
  }

  #[DataProvider('outages')]
  public function testAnOutageIsLoggedAndReportedInsteadOfThrown(\Throwable $outage): void
  {
    $this->inner->method('replaceMany')->willThrowException($outage);

    $this->persister($this->inner)->replaceMany([new \stdClass()]);

    $this->assertCount(1, $this->log->getRecords());
    $this->assertTrue($this->log->hasErrorThatContains('fos:elastica:populate'));
    $this->assertCount(1, $this->reports, 'Bugsnag does not see the log, so the outage is reported too');
    $this->assertSame($outage, $this->reports[0]->getOriginalError());
  }

  /**
   * @return array<string, array{\Throwable}>
   */
  public static function outages(): array
  {
    return [
      'no node is reachable' => [new NoNodeAvailableException('No alive nodes found in your cluster')],
      'the cluster answers 5xx' => [new ServerResponseException('Service unavailable', 503)],
      'the whole request is rate limited' => [new ClientResponseException('Too many requests', 429)],
      'every failed entry is 503 or 429' => [self::bulkFailure(503, 429, 503)],
      'the network fails' => [new class('timeout') extends \RuntimeException implements NetworkExceptionInterface {
        #[\Override]
        public function getRequest(): never
        {
          throw new \LogicException('not needed');
        }
      }],
    ];
  }

  #[DataProvider('bugs')]
  public function testABugStillSurfaces(\Throwable $bug): void
  {
    $this->inner->method('replaceMany')->willThrowException($bug);

    try {
      $this->persister($this->inner)->replaceMany([new \stdClass()]);
      $this->fail('A bug must not be swallowed');
    } catch (\Throwable $surfaced) {
      $this->assertSame($bug, $surfaced);
    }

    $this->assertSame([], $this->log->getRecords());
    $this->assertSame([], $this->reports);
  }

  /**
   * @return array<string, array{\Throwable}>
   */
  public static function bugs(): array
  {
    return [
      'a bad request' => [new ClientResponseException('mapper_parsing_exception', 400)],
      'one failed entry is a bad document' => [self::bulkFailure(503, 400)],
      'every failed entry is a bad document' => [self::bulkFailure(400, 404)],
      'a bulk failure without a status' => [self::bulkFailure(0)],
      'a bulk failure without entries' => [new BulkException('failed')],
    ];
  }

  /**
   * The exception Elastica throws when Elasticsearch answers 200 and fails single entries.
   */
  private static function bulkFailure(int ...$statuses): BulkResponseException
  {
    $responses = array_map(static fn (int $status): BulkResponse => new BulkResponse(
      ['_index' => 'app_user', '_id' => (string) $status, 'status' => $status, 'error' => ['type' => 'unavailable_shards_exception', 'reason' => 'primary shard is not active']],
      new Action(Action::OP_TYPE_INDEX),
      'index'
    ), $statuses);

    return new BulkResponseException(new ResponseSet(new Response('{}', 200), $responses));
  }

  public function testEveryWriteIsGuarded(): void
  {
    $outage = new NoNodeAvailableException('down');
    foreach (['insertOne', 'replaceOne', 'deleteOne'] as $method) {
      $this->inner->method($method)->willThrowException($outage);
    }
    foreach (['insertMany', 'replaceMany', 'deleteMany'] as $method) {
      $this->inner->method($method)->willThrowException($outage);
    }
    $this->inner->method('deleteById')->willThrowException($outage);
    $this->inner->method('deleteManyByIdentifiers')->willThrowException($outage);

    $persister = $this->persister($this->inner);
    $object = new \stdClass();

    $persister->insertOne($object);
    $persister->replaceOne($object);
    $persister->deleteOne($object);
    $persister->deleteById('1');
    $persister->insertMany([$object]);
    $persister->replaceMany([$object]);
    $persister->deleteMany([$object]);
    $persister->deleteManyByIdentifiers(['1']);

    $this->assertCount(8, $this->log->getRecords());
    $this->assertCount(8, $this->reports);
  }

  public function testASuccessfulWriteReachesTheInnerPersisterWithoutLogging(): void
  {
    $inner = $this->createMock(ObjectPersisterInterface::class);
    $inner->expects($this->once())->method('deleteManyByIdentifiers')->with(['a', 'b'], 'routing');

    $this->persister($inner)->deleteManyByIdentifiers(['a', 'b'], 'routing');

    $this->assertSame([], $this->log->getRecords());
    $this->assertSame([], $this->reports);
  }

  public function testItHandlesWhatTheInnerPersisterHandles(): void
  {
    $this->inner->method('handlesObject')->willReturn(true);

    $this->assertTrue($this->persister($this->inner)->handlesObject(new \stdClass()));
  }
}
