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
  ) {
    parent::__construct($translator, $serializer, $cache);
  }

  public function createBasicUserDataResponse(User $user, ?string $attributes = null): BasicUserDataResponse
  {
    if (null === $attributes || '' === $attributes || '0' === $attributes) {
      $attributes_list = ['id', 'username'];
    } elseif ('ALL' === $attributes) {
      $attributes_list = ['id', 'username', 'avatar', 'about', 'currently_working_on', 'projects', 'followers', 'following', 'ranking_score'];
    } else {
      $attributes_list = explode(',', $attributes);
    }

    return new BasicUserDataResponse($this->createBasicUserDataArray($user, $attributes_list));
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

  private function createBasicUserDataArray(User $user, array $attributes_list): array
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
      $data['projects'] = $this->project_manager->countUserProjectsVisibleToCurrentUser((string) $user->getId());
    }

    if (in_array('followers', $attributes_list, true)) {
      $data['followers'] = $this->followers_api_loader->countFollowers($user);
    }

    if (in_array('following', $attributes_list, true)) {
      $data['following'] = $this->followers_api_loader->countFollowing($user);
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

  public function createUsersListResponse(array $users, bool $has_more, ?string $next_cursor, ?string $attributes = null): UsersListResponse
  {
    $users_data = [];
    foreach ($users as $user) {
      $users_data[] = $this->createBasicUserDataResponse($user, $attributes);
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
