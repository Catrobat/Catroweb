<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Admin;

use App\Admin\Comments\CommentsAdmin;
use App\DB\Entity\User\Comment\UserComment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sonata\AdminBundle\Datagrid\DatagridInterface;

/**
 * @internal
 */
#[CoversClass(CommentsAdmin::class)]
#[Group('unit')]
final class CommentsAdminTest extends TestCase
{
  public function testDefaultSortFieldExistsOnUserComment(): void
  {
    $admin = new \ReflectionClass(CommentsAdmin::class)->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(CommentsAdmin::class, 'configureDefaultSortValues');

    /** @var array<string, mixed> $sortValues */
    $sortValues = [];
    $method->invokeArgs($admin, [&$sortValues]);

    $sortField = $sortValues[DatagridInterface::SORT_BY] ?? null;
    $this->assertIsString($sortField);
    $this->assertTrue(new \ReflectionClass(UserComment::class)->hasProperty($sortField));
    $this->assertSame('uploadDate', $sortField);
    $this->assertSame('DESC', $sortValues[DatagridInterface::SORT_ORDER]);
  }
}
