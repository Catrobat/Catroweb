<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project;

use App\Project\ProjectSearchService;
use Elastica\Query\BoolQuery;
use FOS\ElasticaBundle\Finder\TransformedFinder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ProjectSearchService::class)]
#[Group('unit')]
final class ProjectSearchServiceTest extends TestCase
{
  #[DataProvider('blankQueriesProvider')]
  public function testBlankQueriesReturnEmptyWithoutQueryingElasticsearch(string $query): void
  {
    $finder = $this->createMock(TransformedFinder::class);
    $finder->expects($this->never())->method('find');
    $finder->expects($this->never())->method('findPaginated');

    $service = new ProjectSearchService($finder);

    $this->assertSame([], $service->search($query));
    $this->assertSame(0, $service->searchCount($query));
    $this->assertSame(['items' => [], 'has_more' => false], $service->searchPage($query));
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function blankQueriesProvider(): iterable
  {
    yield 'less than' => ['<'];
    yield 'greater than' => ['>'];
    yield 'removed characters and whitespace' => [" < \t >> \n"];
    yield 'empty string' => [''];
    yield 'spaces only' => ['   '];
    yield 'tabs and newlines' => ["\t\n "];
  }

  public function testMultipleSpacesDoNotGenerateBareWildcardTokens(): void
  {
    /** @var \ArrayObject<string, mixed> $captured */
    $captured = new \ArrayObject();
    $finder = $this->createMock(TransformedFinder::class);
    $finder->expects($this->once())->method('find')->willReturnCallback(static function (mixed $query) use ($captured): array {
      $captured['query'] = $query;

      return [];
    });

    $service = new ProjectSearchService($finder);
    $this->assertSame([], $service->search("  < cat \t > jump \n <>  "));

    $this->assertTrue($captured->offsetExists('query'));
    $query = $captured->offsetGet('query');
    $this->assertInstanceOf(BoolQuery::class, $query);
    $json = json_encode($query->toArray(), JSON_THROW_ON_ERROR);
    $this->assertStringContainsString('cat* jump*', $json);
    $this->assertStringNotContainsString(' * ', $json);
  }
}
