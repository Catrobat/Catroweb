<?php

declare(strict_types=1);

namespace App\Api\Services\Search;

use App\Api\Services\Base\AbstractResponseManager;
use App\Api\Services\Followers\FollowersApiLoader;
use App\Api\Services\Projects\ProjectsResponseManager;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Studio\Studio;
use App\DB\Entity\User\User;
use App\Project\ProjectManager;
use App\Studio\StudioManager;
use App\User\UserAvatarService;
use OpenAPI\Server\Model\BasicUserDataResponse;
use OpenAPI\Server\Model\ProjectResponse;
use OpenAPI\Server\Model\SearchResponse;
use OpenAPI\Server\Model\SearchResponseScratchProjectsInner;
use OpenAPI\Server\Model\SearchResponseStudiosInner;
use OpenAPI\Server\Service\SerializerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Translation\TranslatorInterface;

class SearchResponseManager extends AbstractResponseManager
{
  public function __construct(
    TranslatorInterface $translator,
    SerializerInterface $serializer,
    \Psr\Cache\CacheItemPoolInterface $cache,
    protected ProjectsResponseManager $projectsResponseManager,
    protected StudioManager $studioManager,
    private readonly UserAvatarService $user_avatar_service,
    private readonly ProjectManager $project_manager,
    private readonly FollowersApiLoader $followers_loader,
    private readonly Security $security,
  ) {
    parent::__construct($translator, $serializer, $cache);
  }

  public function getSearchResponse(array $projects_response, array $users_response, array $studios_response = []): SearchResponse
  {
    return new SearchResponse([
      'projects' => $projects_response['projects'],
      'projects_total' => $projects_response['projects_total'],
      'users' => $users_response['users'],
      'users_total' => $users_response['users_total'],
      'studios' => $studios_response['studios'] ?? [],
      'studios_total' => $studios_response['studios_total'] ?? 0,
      'scratch_projects' => [],
      'scratch_projects_total' => 0,
    ]);
  }

  public function getUsersSearchResponse(array $users, int $total): array
  {
    $users_data_response = [];
    $users_data_response['users'] = [];
    $users_data_response['users_total'] = $total;

    // One query per count for the whole page instead of three per result.
    $user_ids = array_values(array_filter(array_map(static fn (User $user): ?string => $user->getId(), $users)));
    $viewer = $this->security->getUser();
    $counts = [
      'followers' => $this->followers_loader->getFollowerCountsForUsers($user_ids),
      'following' => $this->followers_loader->getFollowingCountsForUsers($user_ids),
      'projects' => $this->followers_loader->getProjectCountsForUsers($user_ids, $this->project_manager->getCurrentMinorId()),
      // The owner's own count includes their private projects, see ProjectManager::countUserProjectsVisibleToCurrentUser().
      'viewer_id' => $viewer instanceof User ? $viewer->getId() : null,
    ];

    foreach ($users as $user) {
      $user_data = $this->getBasicUserDataResponse($user, $counts);
      $users_data_response['users'][] = $user_data;
    }

    return $users_data_response;
  }

  /**
   * @param array{followers: array<string, int>, following: array<string, int>, projects: array<string, int>, viewer_id: ?string}|null $preloaded_counts Pre-fetched counts to avoid N+1 queries
   */
  public function getBasicUserDataResponse(User $user, ?array $preloaded_counts = null): BasicUserDataResponse
  {
    $id = (string) $user->getId();
    if (null === $preloaded_counts) {
      $projects = $this->project_manager->countUserProjectsVisibleToCurrentUser($id);
      $followers = $user->getFollowers()->count();
      $following = $user->getFollowing()->count();
    } else {
      $projects = $preloaded_counts['viewer_id'] === $id
        ? $this->project_manager->countUserProjectsVisibleToCurrentUser($id)
        : ($preloaded_counts['projects'][$id] ?? 0);
      $followers = $preloaded_counts['followers'][$id] ?? 0;
      $following = $preloaded_counts['following'][$id] ?? 0;
    }

    return new BasicUserDataResponse([
      'id' => $user->getId(),
      'username' => $user->getUsername(),
      'avatar' => $this->user_avatar_service->getVariants($user),
      'projects' => $projects,
      'followers' => $followers,
      'following' => $following,
    ]);
  }

  /**
   * @param Studio[] $studios
   */
  public function getStudiosSearchResponse(array $studios, int $total, ?User $viewer = null): array
  {
    $studios_data_response = [];
    $studios_data_response['studios'] = [];
    $studios_data_response['studios_total'] = $total;

    foreach ($studios as $studio) {
      $studios_data_response['studios'][] = new SearchResponseStudiosInner([
        'id' => $studio->getId(),
        'name' => $studio->getName(),
        'description' => $studio->getDescription(),
        'cover' => $this->studioManager->getCoverVariants($studio),
        'members_count' => $this->studioManager->countStudioUsers($studio),
        'projects_count' => $this->studioManager->countStudioProjects($studio, $viewer),
      ]);
    }

    return $studios_data_response;
  }

  /**
   * @param list<array{id: string, name: string, username: string}> $scratch_projects
   */
  public function getScratchProjectsSearchResponse(array $scratch_projects, int $total): array
  {
    return [
      'scratch_projects' => array_map(static fn (array $project): SearchResponseScratchProjectsInner => new SearchResponseScratchProjectsInner($project), $scratch_projects),
      'scratch_projects_total' => $total,
    ];
  }

  public function getProjectsSearchResponse(array $projects, int $total): array
  {
    $projects_data_response = [];
    $projects_data_response['projects'] = [];
    $projects_data_response['projects_total'] = $total;

    /** @var Project $project */
    foreach ($projects as $project) {
      $project_data = $this->getProjectDataResponse($project);
      $projects_data_response['projects'][] = $project_data;
    }

    return $projects_data_response;
  }

  public function getProjectDataResponse(Project $project): ProjectResponse
  {
    return $this->projectsResponseManager->createProjectDataResponse($project, null);
  }
}
