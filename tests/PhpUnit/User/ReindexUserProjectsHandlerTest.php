<?php

declare(strict_types=1);

namespace Tests\PhpUnit\User;

use App\DB\Entity\Project\Project;
use App\User\ReindexUserProjects;
use App\User\ReindexUserProjectsHandler;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\UnitOfWork;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ReindexUserProjectsHandler::class)]
final class ReindexUserProjectsHandlerTest extends TestCase
{
  public function testReindexesEveryProjectOfTheUserInBatches(): void
  {
    $first = array_map(static fn (int $i): string => sprintf('p%03d', $i), range(1, ReindexUserProjectsHandler::BATCH));
    $second = ['p999'];

    $queried_after = [];
    $reindexed = [];
    $this->runHandler([$first, $second], $queried_after, $reindexed);

    $this->assertSame(['', 'p100'], $queried_after, 'the second batch continues after the last id of the first');
    $this->assertSame([...$first, ...$second], $reindexed);
  }

  public function testAUserWithoutProjectsIndexesNothing(): void
  {
    $queried_after = [];
    $reindexed = [];
    $this->runHandler([[]], $queried_after, $reindexed);

    $this->assertSame([''], $queried_after);
    $this->assertSame([], $reindexed);
  }

  /**
   * @param list<list<string>> $pages         the ids each query returns
   * @param list<string>       $queried_after
   * @param list<string>       $reindexed
   */
  private function runHandler(array $pages, array &$queried_after, array &$reindexed): void
  {
    $query = $this->createStub(Query::class);
    $query->method('setParameter')->willReturnCallback(static function (string $name, mixed $value) use (&$queried_after, $query): Query {
      if ('after' === $name) {
        $queried_after[] = $value;
      }

      return $query;
    });
    $query->method('setMaxResults')->willReturnSelf();
    $query->method('getSingleColumnResult')->willReturnCallback(static function () use (&$pages): array {
      return array_shift($pages) ?? [];
    });

    $repository = $this->createStub(EntityRepository::class);
    $repository->method('findBy')->willReturnCallback(function (array $criteria): array {
      return array_map(function (string $id): Project {
        $project = $this->createStub(Project::class);
        $project->method('getId')->willReturn($id);

        return $project;
      }, $criteria['id']);
    });

    $entity_manager = $this->createStub(EntityManagerInterface::class);
    $entity_manager->method('createQuery')->willReturn($query);
    $entity_manager->method('getRepository')->willReturn($repository);
    $entity_manager->method('getUnitOfWork')->willReturn($this->createStub(UnitOfWork::class));

    $persister = $this->createStub(ObjectPersisterInterface::class);
    $persister->method('replaceMany')->willReturnCallback(static function (array $projects) use (&$reindexed): void {
      foreach ($projects as $project) {
        $reindexed[] = (string) $project->getId();
      }
    });

    (new ReindexUserProjectsHandler($entity_manager, $persister))(new ReindexUserProjects('user-1'));
  }
}
