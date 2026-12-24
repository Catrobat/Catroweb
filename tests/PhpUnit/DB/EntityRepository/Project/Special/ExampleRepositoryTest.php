<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\Project\Special;

use App\DB\Entity\Project\Special\ExampleProject;
use App\DB\EntityRepository\Project\Special\ExampleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ExampleRepository::class)]
#[Group('unit')]
final class ExampleRepositoryTest extends TestCase
{
  public function testGetExampleProjectsCountStripsOrderByFromGeneratedDql(): void
  {
    /** @var \ArrayObject<int, string> $capturedDql */
    $capturedDql = new \ArrayObject();

    $query = $this->createStub(Query::class);
    $query->method('setParameters')->willReturnSelf();
    $query->method('setFirstResult')->willReturnSelf();
    $query->method('setMaxResults')->willReturnSelf();
    $query->method('getSingleScalarResult')->willReturn('5');

    $em = $this->createMock(EntityManagerInterface::class);
    $em->method('getClassMetadata')->willReturn(new ClassMetadata(ExampleProject::class));
    $em->method('getExpressionBuilder')->willReturn(new Expr());
    $em->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($em));
    $em->expects($this->once())->method('createQuery')->willReturnCallback(
      static function (string $dql) use ($capturedDql, $query): Query {
        $capturedDql->offsetSet(0, $dql);

        return $query;
      },
    );

    $registry = $this->createStub(ManagerRegistry::class);
    $registry->method('getManagerForClass')->willReturn($em);

    $repository = new ExampleRepository($registry);

    $this->assertSame(5, $repository->getExampleProjectsCount(false, null, '1.0'));
    $this->assertTrue($capturedDql->offsetExists(0));

    $dql = (string) $capturedDql->offsetGet(0);
    $this->assertStringContainsString('count(e.id)', strtolower($dql));
    $this->assertStringNotContainsString('order by', strtolower($dql));
  }

  #[DataProvider('provideMaxVersions')]
  public function testGetExampleProjectsOrdersByPriorityWithTheIdAsTieBreaker(?string $max_version): void
  {
    /** @var \ArrayObject<int, string> $capturedDql */
    $capturedDql = new \ArrayObject();

    $query = $this->createStub(Query::class);
    $query->method('setParameters')->willReturnSelf();
    $query->method('setFirstResult')->willReturnSelf();
    $query->method('setMaxResults')->willReturnSelf();
    $query->method('getResult')->willReturn([]);

    $em = $this->createMock(EntityManagerInterface::class);
    $em->method('getClassMetadata')->willReturn(new ClassMetadata(ExampleProject::class));
    $em->method('getExpressionBuilder')->willReturn(new Expr());
    $em->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($em));
    $em->expects($this->once())->method('createQuery')->willReturnCallback(
      static function (string $dql) use ($capturedDql, $query): Query {
        $capturedDql->offsetSet(0, $dql);

        return $query;
      },
    );

    $registry = $this->createStub(ManagerRegistry::class);
    $registry->method('getManagerForClass')->willReturn($em);

    $repository = new ExampleRepository($registry);

    $this->assertSame([], $repository->getExampleProjects(false, null, 10, 0, null, $max_version));

    $this->assertStringContainsString('order by e.priority desc, e.id asc', strtolower((string) $capturedDql->offsetGet(0)));
  }

  /**
   * @return \Iterator<string, array{?string}>
   */
  public static function provideMaxVersions(): \Iterator
  {
    yield 'without max version' => [null];
    yield 'with max version' => ['1.0'];
  }
}
