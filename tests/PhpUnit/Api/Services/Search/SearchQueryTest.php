<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api\Services\Search;

use App\Api\Services\Search\SearchQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(SearchQuery::class)]
final class SearchQueryTest extends TestCase
{
  #[Group('unit')]
  #[DataProvider('provideQueriesWithinTheLimits')]
  public function testQueriesWithinTheLimitsAreSplitIntoWords(string $query, array $expected_words): void
  {
    $this->assertSame($expected_words, SearchQuery::words($query));
  }

  public static function provideQueriesWithinTheLimits(): \Generator
  {
    yield 'whitespace is collapsed' => ["  cat \t\n jump ", ['cat', 'jump']];
    yield 'only whitespace' => ["  \t ", []];
    yield 'characters at the maximum' => [str_repeat('界', SearchQuery::MAX_LENGTH), [str_repeat('界', SearchQuery::MAX_LENGTH)]];
    yield 'words at the maximum' => [rtrim(str_repeat('cat ', SearchQuery::MAX_WORDS)), array_fill(0, SearchQuery::MAX_WORDS, 'cat')];
  }

  #[Group('unit')]
  #[DataProvider('provideQueriesOverTheLimits')]
  public function testQueriesOverTheLimitsAreRejected(string $query): void
  {
    $this->assertNull(SearchQuery::words($query));
  }

  public static function provideQueriesOverTheLimits(): \Generator
  {
    yield 'one character too many' => [str_repeat('界', SearchQuery::MAX_LENGTH + 1)];
    yield 'one word too many' => [rtrim(str_repeat('cat ', SearchQuery::MAX_WORDS + 1))];
  }

  #[Group('unit')]
  public function testInvalidQueryResponseIsABadRequest(): void
  {
    $error = SearchQuery::invalidQueryResponse()->getError();

    $this->assertNotNull($error);
    $this->assertSame('invalid_query', $error->getType());
    $this->assertSame(400, $error->getCode());
  }

  #[Group('unit')]
  public function testInvalidQueryResponseNamesTheParameter(): void
  {
    $error = SearchQuery::invalidQueryResponse('search')->getError();

    $this->assertNotNull($error);
    $this->assertStringStartsWith('search must have at most', (string) $error->getMessage());
  }
}
