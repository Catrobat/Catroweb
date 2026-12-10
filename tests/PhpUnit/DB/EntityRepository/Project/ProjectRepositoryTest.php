<?php

declare(strict_types=1);

namespace Tests\PhpUnit\DB\EntityRepository\Project;

use App\DB\EntityRepository\Project\ProjectRepository;
use Elastica\Query\BoolQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ProjectRepository::class)]
#[Group('unit')]
final class ProjectRepositoryTest extends TestCase
{
  public function testSetFlavorConstraintElasticaAddsOnlyMustNotForNegatedFlavor(): void
  {
    $qb = new BoolQuery();
    $this->invokeSetFlavorConstraintElastica($qb, '!PocketCode');

    $json = json_encode($qb->toArray(), JSON_THROW_ON_ERROR);
    $this->assertStringContainsString('must_not', $json);
    $this->assertStringContainsString('pocketcode', $json);
    $this->assertStringNotContainsString('wildcard', $json);
    $this->assertStringNotContainsString('!pocketcode', $json);
  }

  public function testSetFlavorConstraintElasticaAddsWildcardsForPositiveFlavor(): void
  {
    $qb = new BoolQuery();
    $this->invokeSetFlavorConstraintElastica($qb, ' Embroidery ');

    $json = json_encode($qb->toArray(), JSON_THROW_ON_ERROR);
    $this->assertStringContainsString('wildcard', $json);
    $this->assertStringContainsString('embroidery', $json);
    $this->assertStringNotContainsString('must_not', $json);
  }

  public function testSetFlavorConstraintElasticaLeavesQueryEmptyForBlankAndBareBang(): void
  {
    foreach ([null, '', '   ', '!'] as $emptyFlavor) {
      $qb = new BoolQuery();
      $this->invokeSetFlavorConstraintElastica($qb, $emptyFlavor);

      $this->assertSame([], $qb->getParams());
    }
  }

  private function invokeSetFlavorConstraintElastica(BoolQuery $qb, ?string $flavor): void
  {
    $repository = new \ReflectionClass(ProjectRepository::class)->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(ProjectRepository::class, 'setFlavorConstraintElastica');
    $method->invoke($repository, $qb, $flavor);
  }
}
