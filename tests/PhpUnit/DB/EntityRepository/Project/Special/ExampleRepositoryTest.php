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
    $dql = $this->captureDql(static fn (ExampleRepository $repository): int => $repository->getExampleProjectsCount(false, null, '1.0'));

    $this->assertStringContainsString('count(e.id)', $dql);
    $this->assertStringNotContainsString('order by', $dql);
  }

  #[DataProvider('provideMaxVersions')]
  public function testGetExampleProjectsOrdersByPriorityWithTheIdAsTieBreaker(?string $max_version): void
  {
    $dql = $this->captureDql(static fn (ExampleRepository $repository): array => $repository->getExampleProjects(false, null, 10, 0, null, $max_version));

    $this->assertStringContainsString('order by e.priority desc, e.id asc', $dql);
  }

  /**
   * @return \Iterator<string, array{?string}>
   */
  public static function provideMaxVersions(): \Iterator
  {
    yield 'without max version' => [null];
    yield 'with max version' => ['1.0'];
  }

  #[DataProvider('provideQueries')]
  public function testBothQueriesApplyTheVisibilityRulesOfTheOtherPublicLists(\Closure $query): void
  {
    $dql = $this->captureDql($query);

    $this->assertStringContainsString('project.visible = true', $dql);
    $this->assertStringContainsString('project.auto_hidden = false', $dql);
    $this->assertStringContainsString('project.private = false', $dql);
    $this->assertStringContainsString('project.has_missing_files = false', $dql);
    $this->assertStringContainsString('project.debug_build = false', $dql);
    $this->assertStringNotContainsString('not_for_kids', $dql);
  }

  #[DataProvider('provideQueries')]
  public function testDebugBuildRequestsSeeDebugProjects(\Closure $query): void
  {
    $dql = $this->captureDql($query, true);

    $this->assertStringContainsString('project.visible = true', $dql);
    $this->assertStringNotContainsString('debug_build', $dql);
  }

  #[DataProvider('provideQueries')]
  public function testBothQueriesLeaveOutNotForKidsProjectsOfOthersForAMinor(\Closure $query): void
  {
    $dql = $this->captureDql($query, false, 'minor-1');

    $this->assertStringContainsString('(project.not_for_kids = 0 or project.user = :minor_id)', $dql);
  }

  /**
   * @return \Iterator<string, array{\Closure}>
   */
  public static function provideQueries(): \Iterator
  {
    yield 'list' => [static fn (ExampleRepository $repository, bool $debug_build, ?string $minor_id): array => $repository->getExampleProjects($debug_build, null, 10, 0, null, null, $minor_id)];
    yield 'count' => [static fn (ExampleRepository $repository, bool $debug_build, ?string $minor_id): int => $repository->getExampleProjectsCount($debug_build, null, null, $minor_id)];
  }

  /**
   * Runs the query against a repository whose entity manager only records the generated DQL (lower-cased).
   *
   * @param \Closure(ExampleRepository, bool, ?string): mixed $query
   */
  private function captureDql(\Closure $query, bool $debug_build = false, ?string $minor_id = null): string
  {
    /** @var \ArrayObject<int, string> $capturedDql */
    $capturedDql = new \ArrayObject();

    $result = $this->createStub(Query::class);
    $result->method('setParameters')->willReturnSelf();
    $result->method('setFirstResult')->willReturnSelf();
    $result->method('setMaxResults')->willReturnSelf();
    $result->method('getResult')->willReturn([]);
    $result->method('getSingleScalarResult')->willReturn('5');

    $em = $this->createMock(EntityManagerInterface::class);
    $em->method('getClassMetadata')->willReturn(new ClassMetadata(ExampleProject::class));
    $em->method('getExpressionBuilder')->willReturn(new Expr());
    $em->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($em));
    $em->expects($this->once())->method('createQuery')->willReturnCallback(
      static function (string $dql) use ($capturedDql, $result): Query {
        $capturedDql->offsetSet(0, $dql);

        return $result;
      },
    );

    $registry = $this->createStub(ManagerRegistry::class);
    $registry->method('getManagerForClass')->willReturn($em);

    $query(new ExampleRepository($registry), $debug_build, $minor_id);

    $this->assertTrue($capturedDql->offsetExists(0));

    return strtolower((string) $capturedDql->offsetGet(0));
  }
}
