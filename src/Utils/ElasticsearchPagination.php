<?php

declare(strict_types=1);

namespace App\Utils;

use FOS\ElasticaBundle\Finder\TransformedFinder;

final class ElasticsearchPagination
{
  /** Elasticsearch's default index.max_result_window: it rejects any from + size beyond it. */
  public const int MAX_RESULT_WINDOW = 10000;

  /**
   * Offset-paginated find that never asks for hits past the result window.
   * A cursor pointing beyond the window yields an empty page instead of an Elasticsearch error.
   */
  public static function find(TransformedFinder $finder, mixed $query, ?int $limit, int $offset): array
  {
    $offset = max(0, $offset);
    $size = min($limit ?? 10, self::MAX_RESULT_WINDOW - $offset);
    if ($size <= 0) {
      return [];
    }

    return $finder->find($query, $size, ['from' => $offset]);
  }

  /**
   * Offset-paginated find that loads at most $limit hits and uses the total hit count for has_more,
   * so skipped missing Doctrine models never cause duplicate items on the next page.
   *
   * @return array{items: list<mixed>, has_more: bool}
   */
  public static function findPage(TransformedFinder $finder, mixed $query, int $limit, int $offset): array
  {
    $offset = max(0, $offset);
    $size = min($limit, self::MAX_RESULT_WINDOW - $offset);
    if ($size <= 0) {
      return ['items' => [], 'has_more' => false];
    }

    $results = $finder->createPaginatorAdapter($query)->getResults($offset, $size);
    $items = $results->toArray();
    $total = $results->getTotalHits();

    return [
      'items' => $items,
      'has_more' => ($offset + $size) < self::MAX_RESULT_WINDOW && $total > ($offset + $size),
    ];
  }
}
