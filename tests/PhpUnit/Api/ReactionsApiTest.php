<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\ProjectsApi;
use App\Api\Services\AuthenticationManager;
use App\Api\Services\Projects\ProjectsApiFacade;
use App\Api\Services\Reactions\ReactionsApiFacade;
use App\Api\Services\Reactions\ReactionsApiLoader;
use App\Api\Services\Reactions\ReactionsApiProcessor;
use App\Api\Services\Reactions\ReactionsResponseManager;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\ProjectLike;
use App\DB\Entity\User\User;
use App\Project\CodeView\CodeTreeBuilder;
use App\Project\Remix\RemixManager;
use App\Project\Scratch\ScratchManager;
use App\Project\Upload\ResumableUploadStore;
use App\Storage\ScreenshotRepository;
use OpenAPI\Server\Model\ReactionRequest;
use OpenAPI\Server\Model\ReactionSummaryResponse;
use OpenAPI\Server\Model\ReactionUsersResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @internal
 */
#[CoversClass(ProjectsApi::class)]
final class ReactionsApiTest extends TestCase
{
  protected ProjectsApi $object;

  protected Stub&ProjectsApiFacade $facade;

  protected Stub&ReactionsApiFacade $reactions_facade;

  /**
   * @throws \ReflectionException
   * @throws Exception
   */
  #[\Override]
  protected function setUp(): void
  {
    $this->facade = $this->createStub(ProjectsApiFacade::class);
    $this->reactions_facade = $this->createStub(ReactionsApiFacade::class);
    $this->object = $this->createApi(new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage()));
  }

  private function createApi(RateLimiterFactory $reaction_burst_limiter): ProjectsApi
  {
    return new ProjectsApi(
      $this->facade,
      $this->reactions_facade,
      $this->createStub(CodeTreeBuilder::class),
      $this->createStub(RemixManager::class),
      $this->createStub(ScreenshotRepository::class),
      new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage()),
      $reaction_burst_limiter,
      new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage()),
      new \Symfony\Component\HttpFoundation\RequestStack(),
      new \Psr\Log\NullLogger(),
      new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage()),
      new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage()),
      new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage()),
      $this->createStub(ScratchManager::class),
      $this->createStub(ResumableUploadStore::class),
    );
  }

  // ==================== projectsIdReactionPost Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionPostUnauthorized(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $reaction_request = $this->createStub(ReactionRequest::class);

    $response = $this->object->projectsIdReactionPost('id', $reaction_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionPostNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectIfVisibleToCurrentUser')->willReturn(null);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $reaction_request = $this->createStub(ReactionRequest::class);

    $response = $this->object->projectsIdReactionPost('id', $reaction_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionPostNullType(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $project = $this->createStub(Project::class);
    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectIfVisibleToCurrentUser')->willReturn($project);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $reaction_request = $this->createStub(ReactionRequest::class);
    $reaction_request->method('getType')->willReturn(null);

    $response = $this->object->projectsIdReactionPost('id', $reaction_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionPostInvalidType(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $project = $this->createStub(Project::class);
    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectIfVisibleToCurrentUser')->willReturn($project);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $reaction_request = $this->createStub(ReactionRequest::class);
    $reaction_request->method('getType')->willReturn('invalid_type');

    $response = $this->object->projectsIdReactionPost('id', $reaction_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionPostConflict(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $project = $this->createStub(Project::class);
    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectIfVisibleToCurrentUser')->willReturn($project);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $processor = $this->createStub(ReactionsApiProcessor::class);
    $processor->method('addReaction')->willReturn(false);
    $this->reactions_facade->method('getProcessor')->willReturn($processor);

    $reaction_request = $this->createStub(ReactionRequest::class);
    $reaction_request->method('getType')->willReturn('thumbs_up');

    $response = $this->object->projectsIdReactionPost('id', $reaction_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_CONFLICT, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionPost(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $project = $this->createStub(Project::class);
    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectIfVisibleToCurrentUser')->willReturn($project);
    $loader->method('getReactionCounts')->willReturn([
      'total' => 1, 'thumbs_up' => 1, 'smile' => 0, 'love' => 0, 'wow' => 0, 'active_types' => ['thumbs_up'],
    ]);
    $loader->method('getUserReactions')->willReturn([], ['thumbs_up']);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $processor = $this->createStub(ReactionsApiProcessor::class);
    $processor->method('addReaction')->willReturn(true);
    $this->reactions_facade->method('getProcessor')->willReturn($processor);

    $response_manager = $this->createStub(ReactionsResponseManager::class);
    $response_manager->method('createReactionSummaryResponse')
      ->willReturn($this->createStub(ReactionSummaryResponse::class))
    ;
    $this->reactions_facade->method('getResponseManager')->willReturn($response_manager);

    $reaction_request = $this->createStub(ReactionRequest::class);
    $reaction_request->method('getType')->willReturn('thumbs_up');

    $response = $this->object->projectsIdReactionPost('id', $reaction_request, 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_CREATED, $response_code);
    $this->assertInstanceOf(ReactionSummaryResponse::class, $response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionPostCountsOnlyNewReactionsAgainstTheRateLimit(): void
  {
    $api = $this->createApi(new RateLimiterFactory(['id' => 'reaction-burst', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage()));

    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $project = $this->createStub(Project::class);
    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectIfVisibleToCurrentUser')->willReturnCallback(static fn (string $id): ?Project => 'hidden' === $id ? null : $project);
    $loader->method('getUserReactions')->willReturn(['thumbs_up']);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $processor = $this->createStub(ReactionsApiProcessor::class);
    $processor->method('addReaction')->willReturnCallback(static fn (Project $project, User $user, int $type): bool => ProjectLike::TYPE_THUMBS_UP !== $type);
    $this->reactions_facade->method('getProcessor')->willReturn($processor);
    $this->reactions_facade->method('getResponseManager')->willReturn($this->createStub(ReactionsResponseManager::class));

    $react = static function (string $project_id, string $type) use ($api): int {
      $response_code = 200;
      $response_headers = [];
      $api->projectsIdReactionPost($project_id, new ReactionRequest(['type' => $type]), 'en', $response_code, $response_headers);

      return $response_code;
    };

    $this->assertSame(Response::HTTP_NOT_FOUND, $react('hidden', 'love'));
    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $react('visible', 'invalid_type'));
    $this->assertSame(Response::HTTP_CONFLICT, $react('visible', 'thumbs_up'));
    $this->assertSame(Response::HTTP_CREATED, $react('visible', 'love'));
    $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $react('visible', 'wow'));
  }

  // ==================== projectsIdReactionDelete Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionDeleteUnauthorized(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $this->object->projectsIdReactionDelete('id', 'thumbs_up', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionDeleteNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectToRemoveReaction')->willReturn(null);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $this->object->projectsIdReactionDelete('id', 'thumbs_up', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionDeleteInvalidType(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $project = $this->createStub(Project::class);
    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectToRemoveReaction')->willReturn($project);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $this->object->projectsIdReactionDelete('id', 'invalid_type', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionDelete(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $project = $this->createStub(Project::class);
    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectToRemoveReaction')->willReturn($project);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $processor = $this->createStub(ReactionsApiProcessor::class);
    $this->reactions_facade->method('getProcessor')->willReturn($processor);

    $this->object->projectsIdReactionDelete('id', 'thumbs_up', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NO_CONTENT, $response_code);
  }

  // ==================== projectsIdReactionsGet Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionsGetNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectIfReadableByCurrentUser')->willReturn(null);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $response = $this->object->projectsIdReactionsGet('id', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionsGetAuthenticated(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $project = $this->createStub(Project::class);
    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectIfReadableByCurrentUser')->willReturn($project);
    $loader->method('getReactionCounts')->willReturn([
      'total' => 5, 'thumbs_up' => 2, 'smile' => 1, 'love' => 1, 'wow' => 1, 'active_types' => ['thumbs_up', 'smile', 'love', 'wow'],
    ]);
    $loader->method('getUserReactions')->willReturn(['thumbs_up', 'love']);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $response_manager = $this->createStub(ReactionsResponseManager::class);
    $response_manager->method('createReactionSummaryResponse')
      ->willReturn($this->createStub(ReactionSummaryResponse::class))
    ;
    $this->reactions_facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->object->projectsIdReactionsGet('id', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(ReactionSummaryResponse::class, $response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionsGetUnauthenticated(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $project = $this->createStub(Project::class);
    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectIfReadableByCurrentUser')->willReturn($project);
    $loader->method('getReactionCounts')->willReturn([
      'total' => 3, 'thumbs_up' => 1, 'smile' => 1, 'love' => 1, 'wow' => 0, 'active_types' => ['thumbs_up', 'smile', 'love'],
    ]);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $response_manager = $this->createStub(ReactionsResponseManager::class);
    $response_manager->method('createReactionSummaryResponse')
      ->willReturn($this->createStub(ReactionSummaryResponse::class))
    ;
    $this->reactions_facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->object->projectsIdReactionsGet('id', 'en', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(ReactionSummaryResponse::class, $response);
  }

  // ==================== projectsIdReactionsUsersGet Tests ====================

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionsUsersGetNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectIfReadableByCurrentUser')->willReturn(null);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $response = $this->object->projectsIdReactionsUsersGet('id', 'en', null, 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionsUsersGet(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $project = $this->createStub(Project::class);
    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectIfReadableByCurrentUser')->willReturn($project);
    $loader->method('getReactionUsersPaginated')->willReturn([
      'data' => [],
      'next_cursor' => null,
      'has_more' => false,
    ]);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $response_manager = $this->createStub(ReactionsResponseManager::class);
    $response_manager->method('createReactionUsersResponse')
      ->willReturn($this->createStub(ReactionUsersResponse::class))
    ;
    $this->reactions_facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->object->projectsIdReactionsUsersGet('id', 'en', null, 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(ReactionUsersResponse::class, $response);
  }

  /**
   * @throws Exception
   */
  #[Group('unit')]
  public function testProjectIdReactionsUsersGetWithTypeFilter(): void
  {
    $response_code = 200;
    $response_headers = [];

    $authentication_manager = $this->createStub(AuthenticationManager::class);
    $authentication_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->reactions_facade->method('getAuthenticationManager')->willReturn($authentication_manager);

    $project = $this->createStub(Project::class);
    $loader = $this->createStub(ReactionsApiLoader::class);
    $loader->method('findProjectIfReadableByCurrentUser')->willReturn($project);
    $loader->method('getReactionUsersPaginated')->willReturn([
      'data' => [],
      'next_cursor' => null,
      'has_more' => false,
    ]);
    $this->reactions_facade->method('getLoader')->willReturn($loader);

    $response_manager = $this->createStub(ReactionsResponseManager::class);
    $response_manager->method('createReactionUsersResponse')
      ->willReturn($this->createStub(ReactionUsersResponse::class))
    ;
    $this->reactions_facade->method('getResponseManager')->willReturn($response_manager);

    $response = $this->object->projectsIdReactionsUsersGet('id', 'en', 'love', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(ReactionUsersResponse::class, $response);
  }
}
