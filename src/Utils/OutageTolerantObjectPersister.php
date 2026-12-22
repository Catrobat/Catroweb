<?php

declare(strict_types=1);

namespace App\Utils;

use Elastic\Elasticsearch\Exception\ServerResponseException;
use Elastic\Transport\Exception\NoNodeAvailableException;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Wraps the object persister of an index's Doctrine listener (see Kernel::process()), so that the search index being
 * unreachable only costs the search: the listener runs in the request right after the database was written, and an
 * exception here would end a login, a registration or an upload that already succeeded. The failure is logged and the
 * index is out of date until `fos:elastica:populate` rebuilds it (docs/operations/Search-Index.md).
 *
 * Only outages are swallowed: an unreachable cluster, a timeout or a 5xx answer. A 4xx answer (a mapping or a query
 * that is wrong) is a bug and still surfaces.
 */
#[Exclude]
final readonly class OutageTolerantObjectPersister implements ObjectPersisterInterface
{
  public function __construct(
    private ObjectPersisterInterface $inner,
    private LoggerInterface $logger,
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
    } catch (NoNodeAvailableException|ServerResponseException|ClientExceptionInterface $exception) {
      $this->logger->error(
        'The search index could not be updated (Elasticsearch is unavailable); run fos:elastica:populate to rebuild it.',
        ['operation' => $operation, 'exception' => $exception]
      );
    }
  }
}
