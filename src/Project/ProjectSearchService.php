<?php

declare(strict_types=1);

namespace App\Project;

use App\Utils\ElasticsearchPagination;
use Elastica\Query\BoolQuery;
use Elastica\Query\QueryString;
use Elastica\Query\Range;
use Elastica\Query\Terms;
use Elastica\Util;
use FOS\ElasticaBundle\Finder\TransformedFinder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class ProjectSearchService
{
  public function __construct(
    #[Autowire(service: 'fos_elastica.finder.app_program')]
    private readonly TransformedFinder $program_finder,
  ) {
  }

  public function search(string $query, ?int $limit = 20, int $offset = 0, string $max_version = '', ?string $flavor = null, bool $is_debug_request = false): array
  {
    $project_query = $this->projectSearchQuery($query, $max_version, $flavor, $is_debug_request);
    if (null === $project_query) {
      return [];
    }

    return ElasticsearchPagination::find($this->program_finder, $project_query, $limit, $offset);
  }

  /**
   * @return array{items: list<mixed>, has_more: bool}
   */
  public function searchPage(string $query, int $limit = 20, int $offset = 0, string $max_version = '', ?string $flavor = null, bool $is_debug_request = false): array
  {
    $project_query = $this->projectSearchQuery($query, $max_version, $flavor, $is_debug_request);
    if (null === $project_query) {
      return ['items' => [], 'has_more' => false];
    }

    return ElasticsearchPagination::findPage($this->program_finder, $project_query, $limit, $offset);
  }

  public function searchCount(string $query, string $max_version = '', ?string $flavor = null, bool $is_debug_request = false): int
  {
    $project_query = $this->projectSearchQuery($query, $max_version, $flavor, $is_debug_request);
    if (null === $project_query) {
      return 0;
    }

    $paginator = $this->program_finder->findPaginated($project_query);

    return $paginator->getNbResults();
  }

  private function projectSearchQuery(string $query, string $max_version = '', ?string $flavor = null, bool $is_debug_request = false): ?BoolQuery
  {
    $words = preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if ([] === $words) {
      return null;
    }

    $query = implode(' ', array_map(static fn (string $word): string => Util::escapeTerm($word).'*', $words));

    $query_string = new QueryString();
    $query_string->setQuery($query);
    $query_string->setFields(['id', 'name^3', 'description', 'getUsernameString', 'getTagsString', 'getExtensionsString']);
    $query_string->setAnalyzeWildcard();
    $query_string->setDefaultOperator('AND');

    $bool_query = new BoolQuery();

    $bool_query->addMust(new Terms('private', [false]));
    $bool_query->addMust(new Terms('visible', [true]));
    $bool_query->addMust(new Terms('auto_hidden', [false]));
    $bool_query->addMustNot(new Terms('has_missing_files', [true]));

    if (!$is_debug_request) {
      $bool_query->addMust(new Terms('debug_build', [false]));
    }

    if ('' !== $max_version) {
      $bool_query->addMust(new Range('language_version', ['lte' => $max_version]));
    }

    if (null !== $flavor && '' !== trim($flavor)) {
      $bool_query->addMust(new Terms('flavor', [$flavor]));
    }

    $bool_query->addMust($query_string);

    return $bool_query;
  }
}
