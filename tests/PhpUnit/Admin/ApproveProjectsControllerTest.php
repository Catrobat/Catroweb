<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Admin;

use App\Admin\Projects\ApproveProjects\ApproveProjectsController;
use App\DB\Entity\Project\Project;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sonata\AdminBundle\Admin\AdminInterface;
use Sonata\AdminBundle\Controller\CRUDController;
use Sonata\AdminBundle\Datagrid\DatagridInterface;

/**
 * @internal
 */
#[CoversClass(ApproveProjectsController::class)]
#[Group('unit')]
final class ApproveProjectsControllerTest extends TestCase
{
  public function testGetObjectsArrayByObjectsCollectsCountableAndNonCountableIterables(): void
  {
    $controller = new ApproveProjectsController();
    $method = new \ReflectionMethod(ApproveProjectsController::class, 'getObjectsArrayByObjects');

    $p1 = new Project();
    $p2 = new Project();

    $this->assertSame([$p1, $p2], $method->invoke($controller, [$p1, $p2]));
    $this->assertSame([$p1, $p2], $method->invoke($controller, new \ArrayIterator([$p1, $p2])));
    $generator = static function () use ($p1, $p2): \Generator {
      yield $p1;
      yield $p2;
    };
    $this->assertSame([$p1, $p2], $method->invoke($controller, $generator()));
  }

  public function testRemainingCountAndNextRandomIdUseDatagridResults(): void
  {
    $p1 = new Project();
    $p1->setId('proj-1');
    $p2 = new Project();
    $p2->setId('proj-2');

    $datagrid = $this->createStub(DatagridInterface::class);
    $datagrid->method('getResults')->willReturn(new \ArrayIterator([$p1, $p2]));

    $admin = $this->createStub(AdminInterface::class);
    $admin->method('getDatagrid')->willReturn($datagrid);

    $controller = new ApproveProjectsController();
    new \ReflectionProperty(CRUDController::class, 'admin')->setValue($controller, $admin);

    $countMethod = new \ReflectionMethod(ApproveProjectsController::class, 'getRemainingProjectCount');
    $nextIdMethod = new \ReflectionMethod(ApproveProjectsController::class, 'getNextRandomApproveProjectId');

    $this->assertSame(2, $countMethod->invoke($controller));
    $this->assertContains($nextIdMethod->invoke($controller), ['proj-1', 'proj-2']);
  }
}
