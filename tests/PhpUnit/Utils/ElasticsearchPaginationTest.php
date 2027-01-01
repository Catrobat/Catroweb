<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Utils;

use App\Utils\ElasticsearchPagination;
use FOS\ElasticaBundle\Finder\TransformedFinder;
use FOS\ElasticaBundle\Paginator\TransformedPaginatorAdapter;
use FOS\ElasticaBundle\Paginator\TransformedPartialResults;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ElasticsearchPagination::class)]
final class ElasticsearchPaginationTest extends TestCase
{
  #[DataProvider('pages')]
  public function testNeverRequestsHitsBeyondTheResultWindow(?int $limit, int $offset, ?int $expected_size): void
  {
    $requested = null;
    $finder = $this->createStub(TransformedFinder::class);
    $finder->method('find')->willReturnCallback(static function (mixed $query, ?int $size, array $options) use (&$requested): array {
      $requested = [$size, $options['from']];

      return ['hit'];
    });

    $result = ElasticsearchPagination::find($finder, 'query', $limit, $offset);

    if (null === $expected_size) {
      $this->assertSame([], $result);
      $this->assertNull($requested, 'Elasticsearch must not be queried past the window');
    } else {
      $this->assertSame([$expected_size, max(0, $offset)], $requested);
    }
  }

  /**
   * @return array<string, array{?int, int, ?int}>
   */
  public static function pages(): array
  {
    return [
      'first page' => [20, 0, 20],
      'default size' => [null, 0, 10],
      'negative offset is clamped to zero' => [20, -5, 20],
      'min int offset is clamped without overflow' => [10, PHP_INT_MIN, 10],
      'zero limit returns empty without querying' => [0, 0, null],
      'negative limit returns empty without querying' => [-10, 0, null],
      'page crossing the window is trimmed' => [20, 9995, 5],
      'last full page' => [20, 9980, 20],
      'at the window' => [20, 10000, null],
      'far beyond the window' => [20, PHP_INT_MAX, null],
    ];
  }

  public function testFindPageRequestsOnlyLimitAndReportsHasMoreWhenOneEntryIsMissing(): void
  {
    $results = $this->createMock(TransformedPartialResults::class);
    $results->expects($this->once())->method('toArray')->willReturn(['user-1']);
    $results->expects($this->once())->method('getTotalHits')->willReturn(5);

    $adapter = $this->createMock(TransformedPaginatorAdapter::class);
    $adapter->expects($this->once())
      ->method('getResults')
      ->with(0, 2)
      ->willReturn($results)
    ;

    $finder = $this->createMock(TransformedFinder::class);
    $finder->expects($this->once())
      ->method('createPaginatorAdapter')
      ->with('query')
      ->willReturn($adapter)
    ;

    $page = ElasticsearchPagination::findPage($finder, 'query', 2, 0);

    $this->assertSame(['user-1'], $page['items']);
    $this->assertTrue($page['has_more']);
  }

  public function testFindPageReturnsHasMoreFalseOnLastPage(): void
  {
    $results = $this->createMock(TransformedPartialResults::class);
    $results->expects($this->once())->method('toArray')->willReturn(['user-3']);
    $results->expects($this->once())->method('getTotalHits')->willReturn(3);

    $adapter = $this->createMock(TransformedPaginatorAdapter::class);
    $adapter->expects($this->once())
      ->method('getResults')
      ->with(2, 2)
      ->willReturn($results)
    ;

    $finder = $this->createMock(TransformedFinder::class);
    $finder->expects($this->once())
      ->method('createPaginatorAdapter')
      ->with('query')
      ->willReturn($adapter)
    ;

    $page = ElasticsearchPagination::findPage($finder, 'query', 2, 2);

    $this->assertSame(['user-3'], $page['items']);
    $this->assertFalse($page['has_more']);
  }
}
