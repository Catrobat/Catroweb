<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\SearchApi;
use App\Api\Services\Followers\FollowersApiLoader;
use App\Api\Services\Projects\ProjectsResponseManager;
use App\Api\Services\Search\SearchApiFacade;
use App\Api\Services\Search\SearchResponseManager;
use App\DB\Entity\Studio\Studio;
use App\Project\ProjectManager;
use App\Project\Scratch\ScratchSearch;
use App\Studio\StudioManager;
use App\Studio\StudioSearchService;
use App\User\UserAvatarService;
use OpenAPI\Server\Model\ErrorResponse;
use OpenAPI\Server\Model\SearchResponse;
use OpenAPI\Server\Service\JmsSerializer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(SearchApi::class)]
final class SearchApiTest extends TestCase
{
  /**
   * @throws \JsonException
   * @throws Exception
   */
  #[Group('unit')]
  public function testSearchGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $response = $this->createSearchApi($this->createStub(SearchApiFacade::class))->searchGet('query', 'type', 20, null, $response_code, $response_headers);

    $this->assertEquals(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(SearchResponse::class, $response);
  }

  #[Group('unit')]
  public function testOversizedQueriesAreRejectedBeforeSearching(): void
  {
    $facade = $this->createMock(SearchApiFacade::class);
    $facade->expects($this->never())->method('getProjectSearchService');
    $facade->expects($this->never())->method('getScratchSearch');
    $api = $this->createSearchApi($facade);

    foreach (['all' => str_repeat('界', 201), 'scratch' => str_repeat("cat\t", 20).'jump'] as $type => $query) {
      $response_code = 200;
      $response_headers = [];
      $response = $api->searchGet($query, $type, 20, null, $response_code, $response_headers);

      $this->assertSame(Response::HTTP_BAD_REQUEST, $response_code);
      $this->assertInstanceOf(ErrorResponse::class, $response);
      $this->assertSame('invalid_query', $response->getError()?->getType());
    }
  }

  #[Group('unit')]
  public function testSearchAcceptsBothLimitsAndNormalizesWhitespace(): void
  {
    // 20 words, 200 Unicode characters including two spaces per separator.
    $word = str_repeat('界', 8);
    $query = str_repeat($word.'  ', 19).'0123456789';
    $scratch_search = $this->createMock(ScratchSearch::class);
    $scratch_search->expects($this->once())->method('search')
      ->with(str_repeat($word.' ', 19).'0123456789', 20, 0, $this->anything())
      ->willReturn(['projects' => [], 'total' => 0])
    ;
    $facade = $this->createStub(SearchApiFacade::class);
    $facade->method('getScratchSearch')->willReturn($scratch_search);
    $response_code = 200;
    $response_headers = [];

    $this->createSearchApi($facade)->searchGet($query, 'scratch', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  /**
   * Scratch's live search is slow when not cached, so the default search must not wait for it.
   *
   * @throws \JsonException
   * @throws Exception
   */
  #[Group('unit')]
  public function testDefaultSearchDoesNotAskScratch(): void
  {
    $scratch_search = $this->createMock(ScratchSearch::class);
    $scratch_search->expects($this->never())->method('search');
    $facade = $this->createStub(SearchApiFacade::class);
    $facade->method('getScratchSearch')->willReturn($scratch_search);
    $response_code = 200;
    $response_headers = [];

    $this->createSearchApi($facade)->searchGet('query', 'all', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  /**
   * The search page sends type=scratch next to every search: it must not use up the budget of the other searches.
   *
   * @throws \JsonException
   * @throws Exception
   */
  #[Group('unit')]
  public function testScratchSearchHasItsOwnRateLimit(): void
  {
    $scratch_search = $this->createStub(ScratchSearch::class);
    $scratch_search->method('search')->willReturn(['projects' => [], 'total' => 0]);
    $facade = $this->createStub(SearchApiFacade::class);
    $facade->method('getScratchSearch')->willReturn($scratch_search);
    $search_api = $this->createSearchApi($facade, 1);

    $codes = [];
    foreach (['all', 'scratch', 'all', 'scratch'] as $type) {
      $response_code = 200;
      $response_headers = [];
      $search_api->searchGet('query', $type, 20, null, $response_code, $response_headers);
      $codes[] = $response_code;
    }

    $this->assertSame([Response::HTTP_OK, Response::HTTP_OK, Response::HTTP_TOO_MANY_REQUESTS, Response::HTTP_TOO_MANY_REQUESTS], $codes);
  }

  /**
   * Clients compare X-Response-Hash to decide whether the body changed, so it has to cover the content of the results.
   *
   * @throws \JsonException
   * @throws Exception
   */
  #[Group('unit')]
  public function testResponseHashChangesWithTheResults(): void
  {
    $studio = $this->createStub(Studio::class);
    $studio->method('getName')->willReturn('Cats', 'Dogs', 'Cats', 'Dogs');
    $studio_search = $this->createStub(StudioSearchService::class);
    $studio_search->method('search')->willReturn([$studio]);
    $studio_search->method('searchCount')->willReturn(1);
    $facade = $this->createStub(SearchApiFacade::class);
    $facade->method('getStudioSearchService')->willReturn($studio_search);
    $facade->method('getResponseManager')->willReturn(new SearchResponseManager(
      $this->createStub(TranslatorInterface::class),
      new JmsSerializer(),
      $this->createStub(CacheItemPoolInterface::class),
      $this->createStub(ProjectsResponseManager::class),
      $this->createStub(StudioManager::class),
      $this->createStub(UserAvatarService::class),
      $this->createStub(ProjectManager::class),
      $this->createStub(FollowersApiLoader::class),
      $this->createStub(Security::class),
    ));
    $search_api = $this->createSearchApi($facade);

    foreach (['studios', 'all'] as $type) {
      $hashes = [];
      foreach (['Cats', 'Dogs'] as $query) {
        $response_code = 200;
        $response_headers = [];
        $search_api->searchGet($query, $type, 20, null, $response_code, $response_headers);
        $hashes[] = $response_headers['X-Response-Hash'];
      }

      $this->assertNotSame($hashes[0], $hashes[1], $type);
    }
  }

  /**
   * @throws Exception
   */
  private function createSearchApi(SearchApiFacade $facade, ?int $limit = null): SearchApi
  {
    $config = null === $limit ? ['policy' => 'no_limit'] : ['policy' => 'fixed_window', 'limit' => $limit, 'interval' => '1 minute'];

    return new SearchApi(
      $facade,
      new RateLimiterFactory(['id' => 'search'] + $config, new InMemoryStorage()),
      new RateLimiterFactory(['id' => 'search_scratch'] + $config, new InMemoryStorage()),
      $this->createStub(RequestStack::class),
    );
  }
}
