<?php

declare(strict_types=1);

namespace App\Api;

use App\Api\Services\Base\AbstractApiController;
use App\Api\Services\Search\SearchApiFacade;
use App\Api\Services\Search\SearchQuery;
use App\Api\Traits\CursorPaginationTrait;
use OpenAPI\Server\Api\SearchApiInterface;
use OpenAPI\Server\Model\ErrorResponse;
use OpenAPI\Server\Model\SearchResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface as RateLimiterFactory;

class SearchApi extends AbstractApiController implements SearchApiInterface
{
  use CursorPaginationTrait;
  use RateLimitTrait;

  public function __construct(
    private readonly SearchApiFacade $facade,
    private readonly RateLimiterFactory $searchBurstLimiter,
    private readonly RateLimiterFactory $searchScratchBurstLimiter,
    private readonly RequestStack $request_stack,
  ) {
  }

  /**
   * @throws \JsonException
   */
  #[\Override]
  public function searchGet(string $query, string $type, int $limit, ?string $cursor, int &$responseCode, array &$responseHeaders): array|ErrorResponse|SearchResponse
  {
    // Elasticsearch only supports offset-based pagination (from/size), not keyset cursors
    $offset = $this->decodeCursorToOffset($cursor);
    $ip = $this->request_stack->getCurrentRequest()?->getClientIp() ?? 'unknown';
    // The search page asks for Scratch alongside every search, so type=scratch has its own budget.
    $limiter = 'scratch' === $type ? $this->searchScratchBurstLimiter : $this->searchBurstLimiter;
    if (null === $this->checkIpRateLimit($ip, $limiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return [];
    }

    $words = SearchQuery::words($query);
    if (null === $words) {
      $responseCode = Response::HTTP_BAD_REQUEST;

      return SearchQuery::invalidQueryResponse();
    }
    if ([] === $words) {
      return [];
    }

    $query = implode(' ', $words);
    switch ($type) {
      case 'projects':
        $result = $this->searchProjects($query, $limit, $offset);
        break;
      case 'users':
        $users = $this->facade->getUserManager()->search($query, $limit, $offset);
        $users_total = $this->facade->getUserManager()->searchCount($query);
        $result = $this->facade->getResponseManager()->getUsersSearchResponse($users, $users_total);
        break;
      case 'studios':
        $studios = $this->facade->getStudioSearchService()->search($query, $limit, $offset);
        $studios_total = $this->facade->getStudioSearchService()->searchCount($query);
        $result = $this->facade->getResponseManager()->getStudiosSearchResponse($studios, $studios_total, $this->facade->getAuthenticationManager()->getAuthenticatedUser());
        break;
      case 'scratch':
        $result = $this->searchScratchProjects($query, $limit, $offset, $ip);
        break;
      case 'all':
      default:
        // No Scratch here: its live search takes ~200 ms when not cached, so clients ask for it separately (type=scratch).
        $projects_response = $this->searchProjects($query, $limit, $offset);

        $users = $this->facade->getUserManager()->search($query, $limit, $offset);
        $users_total = $this->facade->getUserManager()->searchCount($query);
        $users_response = $this->facade->getResponseManager()->getUsersSearchResponse($users, $users_total);

        $studios = $this->facade->getStudioSearchService()->search($query, $limit, $offset);
        $studios_total = $this->facade->getStudioSearchService()->searchCount($query);
        $studios_response = $this->facade->getResponseManager()->getStudiosSearchResponse($studios, $studios_total, $this->facade->getAuthenticationManager()->getAuthenticatedUser());

        $result = $this->facade->getResponseManager()->getSearchResponse($projects_response, $users_response, $studios_response);
        break;
    }

    $responseHeaders['X-Response-Hash'] = md5(json_encode($result, JSON_THROW_ON_ERROR));
    $responseCode = Response::HTTP_OK;

    return $result;
  }

  private function searchProjects(string $query, int $limit, int $offset): array
  {
    // ponytail: post-filter, so a minor's page can be shorter and the total still counts not-for-kids
    // projects; filter in the ES query once not_for_kids and the owner id are indexed.
    $projects = $this->facade->getProjectManager()->filterNotSafeForMinors(
      $this->facade->getProjectSearchService()->search($query, $limit, $offset)
    );
    $projects_total = $this->facade->getProjectSearchService()->searchCount($query);

    return $this->facade->getResponseManager()->getProjectsSearchResponse($projects, $projects_total);
  }

  private function searchScratchProjects(string $query, int $limit, int $offset, string $ip): array
  {
    $result = $this->facade->getScratchSearch()->search($query, $limit, $offset, $ip);

    return $this->facade->getResponseManager()->getScratchProjectsSearchResponse($result['projects'], $result['total']);
  }
}
