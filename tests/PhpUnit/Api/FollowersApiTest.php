<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Api;

use App\Api\FollowersApi;
use App\Api\Services\AuthenticationManager;
use App\Api\Services\Followers\FollowersApiFacade;
use App\Api\Services\Followers\FollowersApiLoader;
use App\Api\Services\Followers\FollowersApiProcessor;
use App\Api\Services\Followers\FollowersResponseManager;
use App\Api\Services\User\UserApiLoader;
use App\DB\Entity\User\User;
use App\User\UserManager;
use Doctrine\Common\Collections\ArrayCollection;
use OpenAPI\Server\Model\FollowersListResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @internal
 */
#[CoversClass(FollowersApi::class)]
final class FollowersApiTest extends TestCase
{
  private FollowersApi $object;
  private \PHPUnit\Framework\MockObject\Stub&FollowersApiFacade $facade;
  private \PHPUnit\Framework\MockObject\Stub&UserManager $user_manager;
  private \PHPUnit\Framework\MockObject\Stub&UserApiLoader $user_api_loader;

  #[\Override]
  protected function setUp(): void
  {
    $this->facade = $this->createStub(FollowersApiFacade::class);
    $this->user_manager = $this->createStub(UserManager::class);
    $this->user_api_loader = $this->createStub(UserApiLoader::class);
    $this->user_api_loader->method('canAccessProfile')->willReturn(true);
    $this->object = new FollowersApi(
      $this->facade,
      $this->user_manager,
      $this->user_api_loader,
      new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage()),
    );
  }

  #[Group('unit')]
  public function testFollowersGetUserNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->user_manager->method('find')->willReturn(null);

    $result = $this->object->usersIdFollowersGet('nonexistent', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testFollowersGetHiddenProfileReturns404(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $this->user_manager->method('find')->willReturn($user);

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $user_api_loader = $this->createStub(UserApiLoader::class);
    $user_api_loader->method('canAccessProfile')->willReturn(false);

    $this->object = new FollowersApi(
      $this->facade,
      $this->user_manager,
      $user_api_loader,
      new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage()),
    );

    $result = $this->object->usersIdFollowersGet('hidden-user', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testFollowersGetSuccess(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $this->user_manager->method('find')->willReturn($user);

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $loader = $this->createStub(FollowersApiLoader::class);
    $loader->method('getFollowers')->willReturn([
      'users' => [],
      'total_followers' => 0,
      'total_following' => 0,
    ]);
    $this->facade->method('getLoader')->willReturn($loader);

    $expected_response = new FollowersListResponse([
      'data' => [],
      'total_followers' => 0,
      'total_following' => 0,
    ]);
    $response_manager = $this->createStub(FollowersResponseManager::class);
    $response_manager->method('createFollowersListResponse')->willReturn($expected_response);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $result = $this->object->usersIdFollowersGet('user-1', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(FollowersListResponse::class, $result);
  }

  #[Group('unit')]
  public function testFollowingGetUserNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $this->user_manager->method('find')->willReturn(null);

    $result = $this->object->usersIdFollowingGet('nonexistent', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
    $this->assertNull($result);
  }

  #[Group('unit')]
  public function testFollowingGetSuccess(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $this->user_manager->method('find')->willReturn($user);

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $loader = $this->createStub(FollowersApiLoader::class);
    $loader->method('getFollowing')->willReturn([
      'users' => [],
      'total_followers' => 0,
      'total_following' => 0,
    ]);
    $this->facade->method('getLoader')->willReturn($loader);

    $expected_response = new FollowersListResponse([
      'data' => [],
      'total_followers' => 0,
      'total_following' => 0,
    ]);
    $response_manager = $this->createStub(FollowersResponseManager::class);
    $response_manager->method('createFollowersListResponse')->willReturn($expected_response);
    $this->facade->method('getResponseManager')->willReturn($response_manager);

    $result = $this->object->usersIdFollowingGet('user-1', 20, null, $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
    $this->assertInstanceOf(FollowersListResponse::class, $result);
  }

  #[Group('unit')]
  public function testFollowPostUnauthenticated(): void
  {
    $response_code = 200;
    $response_headers = [];

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $this->object->usersIdFollowPost('target-user', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
  }

  #[Group('unit')]
  public function testFollowPostSelfFollow(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $this->object->usersIdFollowPost('user-1', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
  }

  #[Group('unit')]
  public function testFollowPostTargetNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $this->user_manager->method('find')->willReturn(null);

    $this->object->usersIdFollowPost('nonexistent', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
  }

  #[Group('unit')]
  public function testFollowPostAlreadyFollowing(): void
  {
    $response_code = 200;
    $response_headers = [];

    $target_user = $this->createStub(User::class);

    $following_collection = new ArrayCollection([$target_user]);

    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $user->method('getFollowing')->willReturn($following_collection);

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $this->user_manager->method('find')->willReturn($target_user);

    $this->object->usersIdFollowPost('user-2', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
  }

  #[Group('unit')]
  public function testFollowPostSuccess(): void
  {
    $response_code = 200;
    $response_headers = [];

    $target_user = $this->createStub(User::class);

    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $user->method('getFollowing')->willReturn(new ArrayCollection());

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $this->user_manager->method('find')->willReturn($target_user);

    $processor = $this->createStub(FollowersApiProcessor::class);
    $this->facade->method('getProcessor')->willReturn($processor);

    $this->object->usersIdFollowPost('user-2', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_OK, $response_code);
  }

  /**
   * A suspended, disabled or consent-pending account 404s like on its profile, and gets no follower.
   */
  #[Group('unit')]
  public function testFollowPostToAHiddenProfileReturns404(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $user->method('getFollowing')->willReturn(new ArrayCollection());

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $this->user_manager->method('find')->willReturn($this->createStub(User::class));

    $processor = $this->createMock(FollowersApiProcessor::class);
    $processor->expects($this->never())->method('followUser');
    $this->facade->method('getProcessor')->willReturn($processor);

    $this->createApiWithProfileAccess(false)->usersIdFollowPost('user-2', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
  }

  #[Group('unit')]
  #[TestWith([true, false])]
  #[TestWith([false, true])]
  public function testFollowPostByOrOfAMinorReturns403(bool $user_is_minor, bool $target_is_minor): void
  {
    $response_code = 200;
    $response_headers = [];

    $target_user = $this->createStub(User::class);
    $target_user->method('isMinor')->willReturn($target_is_minor);

    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $user->method('isMinor')->willReturn($user_is_minor);
    $user->method('getFollowing')->willReturn(new ArrayCollection());

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $this->user_manager->method('find')->willReturn($target_user);

    $processor = $this->createMock(FollowersApiProcessor::class);
    $processor->expects($this->never())->method('followUser');
    $this->facade->method('getProcessor')->willReturn($processor);

    $this->object->usersIdFollowPost('user-2', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_FORBIDDEN, $response_code);
  }

  /**
   * Like removing a reaction: unfollowing an account that got hidden in the meantime still works.
   */
  #[Group('unit')]
  public function testUnfollowDeleteWorksForAHiddenProfile(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $this->user_manager->method('find')->willReturn($this->createStub(User::class));

    $processor = $this->createMock(FollowersApiProcessor::class);
    $processor->expects($this->once())->method('unfollowUser');
    $this->facade->method('getProcessor')->willReturn($processor);

    $this->createApiWithProfileAccess(false)->usersIdUnfollowDelete('user-2', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NO_CONTENT, $response_code);
  }

  #[Group('unit')]
  public function testUnfollowDeleteUnauthenticated(): void
  {
    $response_code = 200;
    $response_headers = [];

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn(null);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $this->object->usersIdUnfollowDelete('target-user', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNAUTHORIZED, $response_code);
  }

  #[Group('unit')]
  public function testUnfollowDeleteSelfUnfollow(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $this->object->usersIdUnfollowDelete('user-1', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response_code);
  }

  #[Group('unit')]
  public function testUnfollowDeleteTargetNotFound(): void
  {
    $response_code = 200;
    $response_headers = [];

    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $this->user_manager->method('find')->willReturn(null);

    $this->object->usersIdUnfollowDelete('nonexistent', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response_code);
  }

  #[Group('unit')]
  public function testUnfollowDeleteSuccess(): void
  {
    $response_code = 200;
    $response_headers = [];

    $target_user = $this->createStub(User::class);

    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);

    $this->user_manager->method('find')->willReturn($target_user);

    $processor = $this->createStub(FollowersApiProcessor::class);
    $this->facade->method('getProcessor')->willReturn($processor);

    $this->object->usersIdUnfollowDelete('user-2', $response_code, $response_headers);

    $this->assertSame(Response::HTTP_NO_CONTENT, $response_code);
  }

  #[Group('unit')]
  public function testFollowDoesNotConsumeRateLimitWhenRejectedBeforeMutation(): void
  {
    $user = $this->createStub(User::class);
    $user->method('getId')->willReturn('user-1');
    $user->method('isMinor')->willReturn(false);
    $user->method('getFollowing')->willReturn(new ArrayCollection());

    $target = $this->createStub(User::class);
    $target->method('getId')->willReturn('user-2');
    $target->method('isMinor')->willReturn(false);

    $auth_manager = $this->createStub(AuthenticationManager::class);
    $auth_manager->method('getAuthenticatedUser')->willReturn($user);
    $this->facade->method('getAuthenticationManager')->willReturn($auth_manager);
    $this->facade->method('getProcessor')->willReturn($this->createStub(FollowersApiProcessor::class));
    $this->user_manager->method('find')->willReturn($target);

    $user_api_loader = $this->createStub(UserApiLoader::class);
    $user_api_loader->method('canAccessProfile')->willReturn(true);

    $api = new FollowersApi(
      $this->facade,
      $this->user_manager,
      $user_api_loader,
      new RateLimiterFactory(['id' => 'follow-burst', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new InMemoryStorage()),
    );

    $headers = [];
    $code = 200;
    $api->usersIdFollowPost('user-1', $code, $headers);
    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $code);

    $code = 200;
    $api->usersIdFollowPost('user-2', $code, $headers);
    $this->assertSame(Response::HTTP_OK, $code);
  }

  private function createApiWithProfileAccess(bool $can_access_profile): FollowersApi
  {
    $user_api_loader = $this->createStub(UserApiLoader::class);
    $user_api_loader->method('canAccessProfile')->willReturn($can_access_profile);

    return new FollowersApi(
      $this->facade,
      $this->user_manager,
      $user_api_loader,
      new RateLimiterFactory(['id' => 'test', 'policy' => 'no_limit'], new InMemoryStorage()),
    );
  }
}
