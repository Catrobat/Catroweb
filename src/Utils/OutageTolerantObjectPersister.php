<?php

declare(strict_types=1);

namespace App\Utils;

use App\System\Log\ExceptionReporter;
use Elastic\Elasticsearch\Exception\ClientResponseException;
use Elastic\Elasticsearch\Exception\ServerResponseException;
use Elastic\Transport\Exception\NoNodeAvailableException;
use Elastica\Exception\Bulk\ResponseException as BulkResponseException;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Wraps the object persister of an index's Doctrine listener (see Kernel::process()), so that the search index being
 * unreachable only costs the search: the listener runs in the request right after the database was written, and an
 * exception here would end a login, a registration or an upload that already succeeded. The failure is logged and the
 * index is out of date until `fos:elastica:populate` rebuilds it (docs/operations/Search-Index.md). Bugsnag does not
 * listen to the log, so the outage is also handed to the ExceptionReporter.
 *
 * Only outages are swallowed: an unreachable cluster, a timeout, a 5xx answer or a 429 (too many requests). Elasticsearch
 * can also answer 200 and fail single entries, e.g. with a 503 while a shard is not ready: that is swallowed when every
 * failed entry is a 429 or 5xx. Any other 4xx answer (a mapping or a query that is wrong) is a bug and still surfaces.
 */
#[Exclude]
final readonly class OutageTolerantObjectPersister implements ObjectPersisterInterface
{
  public function __construct(
    private ObjectPersisterInterface $inner,
    private LoggerInterface $logger,
    private ExceptionReporter $reporter,
  ) {
  }

  #[\Override]
  public function handlesObject(object $object): bool
  {
    return $this->inner->handlesObject($object);
  }

  #[\Override]
  public function insertOne(object $object): void
  {
    $this->tolerate(fn () => $this->inner->insertOne($object), 'insertOne');
  }

  #[\Override]
  public function replaceOne(object $object): void
  {
    $this->tolerate(fn () => $this->inner->replaceOne($object), 'replaceOne');
  }

  #[\Override]
  public function deleteOne(object $object): void
  {
    $this->tolerate(fn () => $this->inner->deleteOne($object), 'deleteOne');
  }

  #[\Override]
  public function deleteById(string $id, string|bool $routing = false): void
  {
    $this->tolerate(fn () => $this->inner->deleteById($id, $routing), 'deleteById');
  }

  #[\Override]
  public function insertMany(array $objects): void
  {
    $this->tolerate(fn () => $this->inner->insertMany($objects), 'insertMany');
  }

  #[\Override]
  public function replaceMany(array $objects): void
  {
    $this->tolerate(fn () => $this->inner->replaceMany($objects), 'replaceMany');
  }

  #[\Override]
  public function deleteMany(array $objects): void
  {
    $this->tolerate(fn () => $this->inner->deleteMany($objects), 'deleteMany');
  }

  #[\Override]
  public function deleteManyByIdentifiers(array $identifiers, string|bool $routing = false): void
  {
    $this->tolerate(fn () => $this->inner->deleteManyByIdentifiers($identifiers, $routing), 'deleteManyByIdentifiers');
  }

  private function tolerate(\Closure $write, string $operation): void
  {
    try {
      $write();
    } catch (\Throwable $exception) {
      if (!$this->isOutage($exception)) {
        throw $exception;
      }

      $this->logger->error(
        'The search index could not be updated (Elasticsearch is unavailable); run fos:elastica:populate to rebuild it.',
        ['operation' => $operation, 'exception' => $exception]
      );
      $this->reporter->report($exception);
    }
  }

  private function isOutage(\Throwable $exception): bool
  {
    if ($exception instanceof NoNodeAvailableException || $exception instanceof ServerResponseException || $exception instanceof ClientExceptionInterface) {
      return true;
    }

    if ($exception instanceof ClientResponseException) {
      return self::isRetryableStatus($exception->getCode());
    }

    if ($exception instanceof BulkResponseException) {
      $failures = $exception->getActionExceptions();

      return [] !== $failures && array_all(
        $failures,
        static fn ($failure): bool => self::isRetryableStatus((int) ($failure->getResponse()->getData()['status'] ?? 0))
      );
    }

    return false;
  }

  /** Too many requests, or the server's own trouble: both pass with time, so the index only needs a rebuild. */
  private static function isRetryableStatus(int $status): bool
  {
    return 429 === $status || $status >= 500;
  }
}
