<?php

declare(strict_types=1);

namespace App\Api\Services\User;

use App\Api\Services\Base\AbstractResponseManager;
use App\Api\Services\Followers\FollowersApiLoader;
use App\DB\Entity\User\User;
use App\Project\ProjectManager;
use App\Security\Authentication\CookieService;
use App\User\UserAvatarService;
use OpenAPI\Server\Model\BasicUserDataResponse;
use OpenAPI\Server\Model\ExtendedUserDataResponse;
use OpenAPI\Server\Model\JWTResponse;
use OpenAPI\Server\Model\UsersListResponse;
use OpenAPI\Server\Service\SerializerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Translation\TranslatorInterface;

class UserResponseManager extends AbstractResponseManager
{
  public function __construct(
    TranslatorInterface $translator,
    SerializerInterface $serializer,
    \Psr\Cache\CacheItemPoolInterface $cache,
    private readonly CookieService $cookie_service,
    private readonly UserAvatarService $user_avatar_service,
    private readonly ProjectManager $project_manager,
    private readonly FollowersApiLoader $followers_api_loader,
    private readonly ?Security $security = null,
  ) {
    parent::__construct($translator, $serializer, $cache);
  }

  public function createBasicUserDataResponse(User $user, ?string $attributes = null): BasicUserDataResponse
  {
    return new BasicUserDataResponse($this->createBasicUserDataArray($user, $this->parseBasicUserAttributes($attributes)));
  }

  /**
   * @return list<string>
   */
  private function parseBasicUserAttributes(?string $attributes): array
  {
    if (null === $attributes || '' === $attributes || '0' === $attributes) {
      return ['id', 'username'];
    }
    if ('ALL' === $attributes) {
      return ['id', 'username', 'avatar', 'about', 'currently_working_on', 'projects', 'followers', 'following', 'ranking_score'];
    }

    return explode(',', $attributes);
  }

  public function createExtendedUserDataResponse(User $user, ?string $attributes = null): ExtendedUserDataResponse
  {
    if (null === $attributes || '' === $attributes || '0' === $attributes) {
      $attributes_list = ['id', 'username', 'email'];
    } elseif ('ALL' === $attributes) {
      $attributes_list = ['id', 'username', 'email', 'avatar', 'about', 'currently_working_on', 'projects', 'followers', 'following'];
    } else {
      $attributes_list = explode(',', $attributes);
    }

    $data = $this->createBasicUserDataArray($user, $attributes_list);
    if (in_array('email', $attributes_list, true)) {
      $data['email'] = $user->getEmail() ?? '';
    }

    return new ExtendedUserDataResponse($data);
  }

  /**
   * @param array{projects?: int, followers?: int, following?: int} $batched_counts
   */
  private function createBasicUserDataArray(User $user, array $attributes_list, array $batched_counts = []): array
  {
    $data = [];
    if (in_array('id', $attributes_list, true)) {
      $data['id'] = $user->getId();
    }

    if (in_array('username', $attributes_list, true)) {
      $data['username'] = $user->getUsername();
    }

    if (in_array('avatar', $attributes_list, true)) {
      $data['avatar'] = $this->user_avatar_service->getVariants($user);
    }

    if (in_array('about', $attributes_list, true)) {
      $data['about'] = $user->getAbout() ?? '';
    }

    if (in_array('currently_working_on', $attributes_list, true)) {
      $data['currently_working_on'] = $user->getCurrentlyWorkingOn() ?? '';
    }

    if (in_array('projects', $attributes_list, true)) {
      $data['projects'] = $batched_counts['projects'] ?? $this->project_manager->countUserProjectsVisibleToCurrentUser((string) $user->getId());
    }

    if (in_array('followers', $attributes_list, true)) {
      $data['followers'] = $batched_counts['followers'] ?? $this->followers_api_loader->countFollowers($user);
    }

    if (in_array('following', $attributes_list, true)) {
      $data['following'] = $batched_counts['following'] ?? $this->followers_api_loader->countFollowing($user);
    }

    if (in_array('ranking_score', $attributes_list, true)) {
      $data['ranking_score'] = $user->getRankingScore() ?? 0;
    }

    if (in_array('ranking_score_recent', $attributes_list, true)) {
      $data['ranking_score_recent'] = $user->getRankingScoreRecent();
    }

    return $data;
  }

  public function createUserProfileResponse(User $user, ?User $viewer): BasicUserDataResponse
  {
    $attributes_list = ['id', 'username', 'avatar', 'about', 'currently_working_on', 'projects', 'followers', 'following'];
    $data = $this->createBasicUserDataArray($user, $attributes_list);

    $data['is_verified'] = $user->isVerified();
    $data['scratch_username'] = $user->isScratchUser() ? $user->getScratchUsername() : '';
    $data['is_followed_by_viewer'] = $viewer instanceof User && $viewer->getFollowing()->contains($user);

    return new BasicUserDataResponse($data);
  }

  /**
   * @param User[] $users
   */
  public function createUsersListResponse(array $users, bool $has_more, ?string $next_cursor, ?string $attributes = null): UsersListResponse
  {
    $attributes_list = $this->parseBasicUserAttributes($attributes);
    $users_data = [];

    if ([] !== $users) {
      $user_ids = array_values(array_filter(
        array_map(static fn (User $user): ?string => $user->getId(), $users),
        static fn (?string $id): bool => null !== $id
      ));
      $viewer = $this->security?->getUser();
      $viewer_id = $viewer instanceof User ? $viewer->getId() : null;

      $project_counts = in_array('projects', $attributes_list, true)
        ? $this->followers_api_loader->getProjectCountsForUsers($user_ids, $this->project_manager->getCurrentMinorId())
        : [];
      $follower_counts = in_array('followers', $attributes_list, true)
        ? $this->followers_api_loader->getFollowerCountsForUsers($user_ids)
        : [];
      $following_counts = in_array('following', $attributes_list, true)
        ? $this->followers_api_loader->getFollowingCountsForUsers($user_ids)
        : [];

      foreach ($users as $user) {
        $user_id = (string) $user->getId();
        $batched = [];
        if (in_array('projects', $attributes_list, true)) {
          $batched['projects'] = (null !== $viewer_id && $viewer_id === $user_id)
            ? $this->project_manager->countUserProjectsVisibleToCurrentUser($user_id)
            : ($project_counts[$user_id] ?? 0);
        }
        if (in_array('followers', $attributes_list, true)) {
          $batched['followers'] = $follower_counts[$user_id] ?? 0;
        }
        if (in_array('following', $attributes_list, true)) {
          $batched['following'] = $following_counts[$user_id] ?? 0;
        }
        $users_data[] = new BasicUserDataResponse($this->createBasicUserDataArray($user, $attributes_list, $batched));
      }
    }

    $response = new UsersListResponse();
    $response->setData($users_data);
    $response->setHasMore($has_more);
    $response->setNextCursor($next_cursor);

    return $response;
  }

  public function createUserRegisteredResponse(string $token, string $refresh_token): JWTResponse
  {
    return new JWTResponse(
      [
        'token' => $token,
        'refresh_token' => $refresh_token,
      ]
    );
  }

  public function addAuthenticationCookiesToHeader(string $token, string $refresh_token, array &$responseHeaders): void
  {
    $responseHeaders['Set-Cookie'] = [
      $this->cookie_service->createBearerTokenCookie($token),
      $this->cookie_service->createRefreshTokenCookie($refresh_token),
    ];
  }

  public function addClearedAuthenticationCookiesToHeader(array &$responseHeaders): void
  {
    $this->cookie_service->addClearedAuthenticationCookiesToHeader($responseHeaders);
  }
}
