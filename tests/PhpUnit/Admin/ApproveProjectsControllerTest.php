<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Admin;

use App\Admin\Projects\ApproveProjects\ApproveProjectsController;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ApproveProjectsController::class)]
#[Group('unit')]
final class ApproveProjectsControllerTest extends TestCase
{
  public function testRemainingCountUsesCountQuery(): void
  {
    $query = $this->createMock(Query::class);
    $query->expects($this->once())
      ->method('getSingleScalarResult')
      ->willReturn(42)
    ;

    $entityManager = $this->createMock(EntityManagerInterface::class);
    $entityManager->expects($this->once())
      ->method('createQuery')
      ->with($this->stringContains('COUNT(p.id)'))
      ->willReturn($query)
    ;

    $controller = new ApproveProjectsController($entityManager);
    $method = new \ReflectionMethod(
      ApproveProjectsController::class,
      'getRemainingProjectCount'
    );

    $this->assertSame(42, $method->invoke($controller));
  }

  public function testNextRandomIdExcludesCurrentProject(): void
  {
    $query = $this->createMock(Query::class);
    $query->expects($this->once())
      ->method('getScalarResult')
      ->willReturn([['id' => 'proj-2']])
    ;

    $queryBuilder = $this->createMock(QueryBuilder::class);
    $queryBuilder->method('select')->willReturnSelf();
    $queryBuilder->method('from')->willReturnSelf();
    $queryBuilder->method('where')->willReturnSelf();

    $andWhereCalls = [];

    $queryBuilder->expects($this->exactly(2))
      ->method('andWhere')
      ->willReturnCallback(function (string $predicate) use ($queryBuilder, &$andWhereCalls) {
        $andWhereCalls[] = $predicate;

        return $queryBuilder;
      })
    ;

    $queryBuilder->expects($this->once())
      ->method('setParameter')
      ->with('exclude_id', 'proj-1')
      ->willReturnSelf()
    ;

    $queryBuilder->method('getQuery')->willReturn($query);

    $entityManager = $this->createStub(EntityManagerInterface::class);
    $entityManager->method('createQueryBuilder')->willReturn($queryBuilder);

    $controller = new ApproveProjectsController($entityManager);
    $method = new \ReflectionMethod(
      ApproveProjectsController::class,
      'getNextRandomApproveProjectId'
    );

    $this->assertSame('proj-2', $method->invoke($controller, 'proj-1'));

    $this->assertContains('p.id != :exclude_id', $andWhereCalls);
  }

  public function testNextRandomIdReturnsNullWhenQueueIsEmpty(): void
  {
    $query = $this->createMock(Query::class);
    $query->expects($this->once())
      ->method('getScalarResult')
      ->willReturn([])
    ;

    $queryBuilder = $this->createStub(QueryBuilder::class);
    $queryBuilder->method('select')->willReturnSelf();
    $queryBuilder->method('from')->willReturnSelf();
    $queryBuilder->method('where')->willReturnSelf();
    $queryBuilder->method('andWhere')->willReturnSelf();
    $queryBuilder->method('getQuery')->willReturn($query);

    $entityManager = $this->createStub(EntityManagerInterface::class);
    $entityManager->method('createQueryBuilder')->willReturn($queryBuilder);

    $controller = new ApproveProjectsController($entityManager);
    $method = new \ReflectionMethod(
      ApproveProjectsController::class,
      'getNextRandomApproveProjectId'
    );

    $this->assertNull($method->invoke($controller));
  }
}
