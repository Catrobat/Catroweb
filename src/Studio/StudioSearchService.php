<?php

declare(strict_types=1);

namespace App\Studio;

use App\Utils\ElasticsearchPagination;
use Elastica\Query\BoolQuery;
use Elastica\Query\QueryString;
use Elastica\Query\Terms;
use Elastica\Util;
use FOS\ElasticaBundle\Finder\TransformedFinder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class StudioSearchService
{
  public function __construct(
    #[Autowire(service: 'fos_elastica.finder.app_studio')]
    private readonly TransformedFinder $studio_finder,
  ) {
  }

  public function search(string $query, int $limit = 20, int $offset = 0): array
  {
    $studio_query = $this->studioSearchQuery($query);
    if (null === $studio_query) {
      return [];
    }

    return ElasticsearchPagination::find($this->studio_finder, $studio_query, $limit, $offset);
  }

  public function searchCount(string $query): int
  {
    $studio_query = $this->studioSearchQuery($query);
    if (null === $studio_query) {
      return 0;
    }

    $paginator = $this->studio_finder->findPaginated($studio_query);

    return $paginator->getNbResults();
  }

  private function studioSearchQuery(string $query): ?BoolQuery
  {
    $words = preg_split('/\s+/u', trim(Util::escapeTerm($query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if ([] === $words) {
      return null;
    }

    $query = implode(' ', array_map(static fn (string $word): string => $word.'*', $words));

    $query_string = new QueryString();
    $query_string->setQuery($query);
    $query_string->setFields(['name^3', 'description']);
    $query_string->setAnalyzeWildcard();
    $query_string->setDefaultOperator('AND');

    $bool_query = new BoolQuery();

    $bool_query->addMust(new Terms('is_enabled', [true]));
    $bool_query->addMust(new Terms('auto_hidden', [false]));

    $bool_query->addMust($query_string);

    return $bool_query;
  }
}
