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
    $query->expects($this->once())->method('getSingleScalarResult')->willReturn(42);

    $em = $this->createMock(EntityManagerInterface::class);
    $em->expects($this->once())
      ->method('createQuery')
      ->with($this->stringContains('COUNT(p.id)'))
      ->willReturn($query)
    ;

    $controller = new ApproveProjectsController($em);
    $method = new \ReflectionMethod(ApproveProjectsController::class, 'getRemainingProjectCount');

    $this->assertSame(42, $method->invoke($controller));
  }

  public function testNextRandomIdExcludesCurrentProject(): void
  {
    $query = $this->createMock(Query::class);
    $query->expects($this->once())->method('getScalarResult')->willReturn([['id' => 'proj-2']]);

    $qb = $this->createMock(QueryBuilder::class);
    $qb->method('select')->willReturnSelf();
    $qb->method('from')->willReturnSelf();
    $qb->method('where')->willReturnSelf();
    $qb->expects($this->exactly(2))->method('andWhere')->willReturnSelf();
    $qb->expects($this->once())->method('setParameter')->with('exclude_id', 'proj-1')->willReturnSelf();
    $qb->method('getQuery')->willReturn($query);

    $em = $this->createStub(EntityManagerInterface::class);
    $em->method('createQueryBuilder')->willReturn($qb);

    $controller = new ApproveProjectsController($em);
    $method = new \ReflectionMethod(ApproveProjectsController::class, 'getNextRandomApproveProjectId');

    $this->assertSame('proj-2', $method->invoke($controller, 'proj-1'));
  }
}
