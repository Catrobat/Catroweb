<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Utils;

use App\Utils\OutageTolerantObjectPersister;
use Elastic\Elasticsearch\Exception\ClientResponseException;
use Elastic\Elasticsearch\Exception\ServerResponseException;
use Elastic\Transport\Exception\NoNodeAvailableException;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Log\LoggerInterface;

/**
 * @internal
 */
#[CoversClass(OutageTolerantObjectPersister::class)]
final class OutageTolerantObjectPersisterTest extends TestCase
{
  private Stub&ObjectPersisterInterface $inner;

  #[\Override]
  protected function setUp(): void
  {
    $this->inner = $this->createStub(ObjectPersisterInterface::class);
  }

  #[DataProvider('outages')]
  public function testAnOutageIsLoggedInsteadOfThrown(\Throwable $outage): void
  {
    $this->inner->method('replaceMany')->willThrowException($outage);
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('error')->with($this->stringContains('fos:elastica:populate'));

    new OutageTolerantObjectPersister($this->inner, $logger)->replaceMany([new \stdClass()]);
  }

  /**
   * @return array<string, array{\Throwable}>
   */
  public static function outages(): array
  {
    return [
      'no node is reachable' => [new NoNodeAvailableException('No alive nodes found in your cluster')],
      'the cluster answers 5xx' => [new ServerResponseException('Service unavailable', 503)],
      'the network fails' => [new class('timeout') extends \RuntimeException implements NetworkExceptionInterface {
        #[\Override]
        public function getRequest(): never
        {
          throw new \LogicException('not needed');
        }
      }],
    ];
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

    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->exactly(8))->method('error');
    $persister = new OutageTolerantObjectPersister($this->inner, $logger);
    $object = new \stdClass();

    $persister->insertOne($object);
    $persister->replaceOne($object);
    $persister->deleteOne($object);
    $persister->deleteById('1');
    $persister->insertMany([$object]);
    $persister->replaceMany([$object]);
    $persister->deleteMany([$object]);
    $persister->deleteManyByIdentifiers(['1']);
  }

  public function testABadRequestStillSurfaces(): void
  {
    $this->inner->method('insertMany')->willThrowException(new ClientResponseException('mapper_parsing_exception', 400));
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->never())->method('error');

    $this->expectException(ClientResponseException::class);

    new OutageTolerantObjectPersister($this->inner, $logger)->insertMany([new \stdClass()]);
  }

  public function testASuccessfulWriteReachesTheInnerPersisterWithoutLogging(): void
  {
    $inner = $this->createMock(ObjectPersisterInterface::class);
    $inner->expects($this->once())->method('deleteManyByIdentifiers')->with(['a', 'b'], 'routing');
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->never())->method('error');

    new OutageTolerantObjectPersister($inner, $logger)->deleteManyByIdentifiers(['a', 'b'], 'routing');
  }

  public function testItHandlesWhatTheInnerPersisterHandles(): void
  {
    $this->inner->method('handlesObject')->willReturn(true);

    $this->assertTrue(new OutageTolerantObjectPersister($this->inner, $this->createStub(LoggerInterface::class))->handlesObject(new \stdClass()));
  }
}
