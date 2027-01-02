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
    private readonly FollowersApiLoader $followers_api_loader,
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

  /**
   * @param User[] $users
   */
  public function getUsersSearchResponse(array $users, int $total): array
  {
    $users_data_response = [
      'users' => [],
      'users_total' => $total,
    ];

    if ([] === $users) {
      return $users_data_response;
    }

    $user_ids = array_values(array_filter(
      array_map(static fn (User $user): ?string => $user->getId(), $users),
      static fn (?string $id): bool => null !== $id
    ));
    $viewer = $this->security->getUser();
    $viewer_id = $viewer instanceof User ? $viewer->getId() : null;
    $minor_id = $this->project_manager->getCurrentMinorId();

    $project_counts = $this->followers_api_loader->getProjectCountsForUsers($user_ids, $minor_id);
    $follower_counts = $this->followers_api_loader->getFollowerCountsForUsers($user_ids);
    $following_counts = $this->followers_api_loader->getFollowingCountsForUsers($user_ids);

    foreach ($users as $user) {
      $user_id = (string) $user->getId();
      $projects_count = (null !== $viewer_id && $viewer_id === $user_id)
        ? $this->project_manager->countUserProjectsVisibleToCurrentUser($user_id)
        : ($project_counts[$user_id] ?? 0);

      $users_data_response['users'][] = new BasicUserDataResponse([
        'id' => $user->getId(),
        'username' => $user->getUsername(),
        'avatar' => $this->user_avatar_service->getVariants($user),
        'projects' => $projects_count,
        'followers' => $follower_counts[$user_id] ?? 0,
        'following' => $following_counts[$user_id] ?? 0,
      ]);
    }

    return $users_data_response;
  }

  /**
   * @param Studio[] $studios
   */
  public function getStudiosSearchResponse(array $studios, int $total, ?User $viewer = null): array
  {
    $studios_data_response = [];
    $studios_data_response['studios'] = [];
    $studios_data_response['studios_total'] = $total;

    $studio_ids = array_filter(
      array_map(static fn (Studio $studio): ?string => $studio->getId(), $studios),
      static fn (?string $id): bool => null !== $id,
    );
    $counts = $this->studioManager->countStudioMembersAndProjectsBatch($studio_ids, $viewer);

    foreach ($studios as $studio) {
      $studio_id = $studio->getId();
      $studios_data_response['studios'][] = new SearchResponseStudiosInner([
        'id' => $studio_id,
        'name' => $studio->getName(),
        'description' => $studio->getDescription(),
        'cover' => $this->studioManager->getCoverVariants($studio),
        'members_count' => $counts['users'][$studio_id ?? ''] ?? 0,
        'projects_count' => $counts['projects'][$studio_id ?? ''] ?? 0,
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
