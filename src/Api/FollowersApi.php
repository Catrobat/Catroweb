<?php

declare(strict_types=1);

namespace App\Api;

use App\Api\Exceptions\ApiErrorResponse;
use App\Api\Services\Base\AbstractApiController;
use App\Api\Services\Followers\FollowersApiFacade;
use App\Api\Services\User\UserApiLoader;
use App\Api\Traits\KeysetCursorTrait;
use App\DB\Entity\User\User;
use App\User\UserManager;
use OpenAPI\Server\Api\FollowersApiInterface;
use OpenAPI\Server\Model\ErrorResponse;
use OpenAPI\Server\Model\FollowersListResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface as RateLimiterFactory;

class FollowersApi extends AbstractApiController implements FollowersApiInterface
{
  use KeysetCursorTrait;
  use RateLimitTrait;

  public function __construct(
    private readonly FollowersApiFacade $facade,
    private readonly UserManager $user_manager,
    private readonly UserApiLoader $user_api_loader,
    private readonly RateLimiterFactory $followBurstLimiter,
  ) {
  }

  #[\Override]
  public function usersIdFollowersGet(string $id, int $limit, ?string $cursor, int &$responseCode, array &$responseHeaders): ErrorResponse|FollowersListResponse|null
  {
    return $this->handleGetList($id, $limit, $cursor, $responseCode, $this->facade->getLoader()->getFollowers(...));
  }

  #[\Override]
  public function usersIdFollowingGet(string $id, int $limit, ?string $cursor, int &$responseCode, array &$responseHeaders): ErrorResponse|FollowersListResponse|null
  {
    return $this->handleGetList($id, $limit, $cursor, $responseCode, $this->facade->getLoader()->getFollowing(...));
  }

  /**
   * @param callable(User, int, ?array{value: string, id: string}): array{users: list<User>, total_followers: int, total_following: int} $load_data
   */
  private function handleGetList(string $id, int $limit, ?string $cursor, int &$responseCode, callable $load_data): ErrorResponse|FollowersListResponse|null
  {
    $user = $this->user_manager->find($id);
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $authenticated_user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();

    if (!$this->user_api_loader->canAccessProfile($user, $authenticated_user)) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return null;
    }

    $cursor_data = $this->decodeKeysetCursor($cursor);
    if (null !== $cursor && '' !== $cursor) {
      // Escape usernames for the cursor delimiter and allow an empty sort value.
      $username = rawurldecode(substr($cursor_data['value'] ?? '', 1));
      if (null === $cursor_data || $this->encodeFollowerCursor($username, $cursor_data['id']) !== $cursor
        || 1 !== preg_match('/\A[a-zA-Z0-9-]{1,36}\z/', $cursor_data['id'])
        || !mb_check_encoding($username, 'UTF-8') || mb_strlen($username, 'UTF-8') > 180) {
        $responseCode = Response::HTTP_BAD_REQUEST;

        return ApiErrorResponse::createModel($responseCode, 'bad_request', 'Invalid cursor.');
      }
      $cursor_data['value'] = $username;
    }

    $page_data = $load_data($user, $limit + 1, $cursor_data);
    $users = $page_data['users'];
    $next_cursor = null;
    if (count($users) > $limit) {
      array_pop($users);
      $last_user = $users[$limit - 1];
      $next_cursor = $this->encodeFollowerCursor((string) $last_user->getUsername(), (string) $last_user->getId());
    }

    $user_ids = array_values(array_filter(
      array_map(static fn (User $u): ?string => $u->getId(), $users),
    ));

    $loader = $this->facade->getLoader();
    $following_ids = [];
    $follows_you_ids = [];
    if ($authenticated_user instanceof User) {
      $following_ids = $loader->getFollowedUserIds($authenticated_user, $user_ids);
      $follows_you_ids = $loader->getFollowerOfUserIds($authenticated_user, $user_ids);
    }

    $follower_counts = $loader->getFollowerCountsForUsers($user_ids);
    $project_counts = $loader->getProjectCountsForUsers($user_ids, $authenticated_user instanceof User && $authenticated_user->isMinor() ? $authenticated_user->getId() : null);

    $responseCode = Response::HTTP_OK;

    return $this->facade->getResponseManager()->createFollowersListResponse(
      $users,
      $page_data['total_followers'],
      $page_data['total_following'],
      $next_cursor,
      $following_ids,
      $follows_you_ids,
      $follower_counts,
      $project_counts,
    );
  }

  private function encodeFollowerCursor(string $username, string $id): string
  {
    return $this->encodeKeysetCursor(':'.rawurlencode($username), $id);
  }

  #[\Override]
  public function usersIdFollowPost(string $id, int &$responseCode, array &$responseHeaders): void
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return;
    }

    if (null === $this->checkUserRateLimit($user, $this->followBurstLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return;
    }

    if ($user->getId() === $id) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return;
    }

    // Like the profile and the follower lists: an account that is hidden from the user can't be followed either.
    $user_to_follow = $this->user_manager->find($id);
    if (!$user_to_follow instanceof User || !$this->user_api_loader->canAccessProfile($user_to_follow, $user)) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    // Minors take no part in following, in either direction; unfollowing stays possible.
    if ($user->isMinor() || $user_to_follow->isMinor()) {
      $responseCode = Response::HTTP_FORBIDDEN;

      return;
    }

    if ($user->getFollowing()->contains($user_to_follow)) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return;
    }

    try {
      $this->facade->getProcessor()->followUser($user, $user_to_follow);
    } catch (\Exception) {
      // Race condition: concurrent request already created the follow
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return;
    }

    $responseCode = Response::HTTP_OK;
  }

  #[\Override]
  public function usersIdUnfollowDelete(string $id, int &$responseCode, array &$responseHeaders): void
  {
    $user = $this->facade->getAuthenticationManager()->getAuthenticatedUser();
    if (!$user instanceof User) {
      $responseCode = Response::HTTP_UNAUTHORIZED;

      return;
    }

    if (null === $this->checkUserRateLimit($user, $this->followBurstLimiter)) {
      $responseCode = Response::HTTP_TOO_MANY_REQUESTS;

      return;
    }

    if ($user->getId() === $id) {
      $responseCode = Response::HTTP_UNPROCESSABLE_ENTITY;

      return;
    }

    $user_to_unfollow = $this->user_manager->find($id);
    if (!$user_to_unfollow instanceof User) {
      $responseCode = Response::HTTP_NOT_FOUND;

      return;
    }

    $this->facade->getProcessor()->unfollowUser($user, $user_to_unfollow);

    $responseCode = Response::HTTP_NO_CONTENT;
  }
}
