<?php

declare(strict_types=1);

namespace App\Api\Services\Projects;

use App\Api\Services\Base\AbstractApiLoader;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Project\ProjectCodeStatistics;
use App\DB\Entity\Project\Special\FeaturedProject;
use App\DB\Entity\User\User;
use App\DB\EntityRepository\Project\ExtensionRepository;
use App\DB\EntityRepository\Project\Special\FeaturedRepository;
use App\DB\EntityRepository\Project\TagRepository;
use App\Project\CatrobatFile\ExtractedFileRepository;
use App\Project\CatrobatFile\ProjectFileRepository;
use App\Project\CatrobatFile\ProjectZipReconstructor;
use App\Project\CodeStatistics\CodeStatisticsService;
use App\Project\ProjectManager;
use App\Project\ProjectSearchService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

class ProjectsApiLoader extends AbstractApiLoader
{
  public function __construct(
    private readonly ProjectManager $project_manager,
    private readonly ProjectSearchService $project_search_service,
    private readonly FeaturedRepository $featured_repository,
    private readonly TagRepository $tag_repository,
    private readonly ExtensionRepository $extension_repository,
    private readonly RequestStack $request_stack,
    private readonly CodeStatisticsService $code_statistics_service,
    protected ProjectFileRepository $file_repository,
    protected ExtractedFileRepository $extracted_file_repository,
    protected LoggerInterface $logger,
    private readonly ProjectZipReconstructor $zip_reconstructor,
    private readonly LockFactory $locks = new LockFactory(new InMemoryStore()),
  ) {
  }

  public function findProjectsByID(string $id, bool $include_private = false): array
  {
    return $this->project_manager->getProjectByID($id, $include_private);
  }

  public function findProjectByID(string $id, bool $include_private = false): ?Project
  {
    $project = $this->findProjectsByID($id, $include_private)[0] ?? null;

    return $project instanceof Project && !$this->project_manager->isHiddenFromCurrentMinor($project) ? $project : null;
  }

  /**
   * The check the project page itself uses: besides what everyone sees, the owner and admins get a moderated project.
   */
  public function findProjectIfVisibleToCurrentUser(string $id): ?Project
  {
    return $this->project_manager->findProjectIfVisibleToCurrentUser($id);
  }

  /**
   * Not filtered for minors here: createProjectsListResponse() does that after it has seen whether there is a next page.
   *
   * @return array{items: list<mixed>, has_more: bool}
   */
  public function searchProjectsPage(string $query, int $limit, int $offset, string $max_version, string $flavor): array
  {
    return $this->project_search_service->searchPage($query, $limit, $offset, $max_version, $flavor);
  }

  public function getProjectsFromCategory(string $category, string $max_version, int $limit, int $offset, string $flavor, ?User $user = null): array
  {
    if ('recommended' === $category) {
      return []; // Feature removed
    }

    return $this->project_manager->filterNotSafeForMinors($this->project_manager->getProjects($category, $max_version, $limit, $offset, $flavor));
  }

  public function getFeaturedProjects(?string $flavor, int $limit, int $offset, string $platform, string $max_version): mixed
  {
    return $this->featured_repository->getFeaturedPrograms($flavor, $limit, $offset, $platform, $max_version);
  }

  public function getRecommendedProjects(string $project_id, string $category, string $max_version, int $limit, int $offset, string $flavor, ?User $user): array
  {
    if ('more_from_user' !== $category) {
      return [];
    }

    $project_user_id = $this->resolveProjectOwnerId($project_id);
    if (null === $project_user_id) {
      return [];
    }

    return $this->project_manager->filterNotSafeForMinors($this->project_manager->getMoreProjectsFromUser($project_user_id, $project_id, $limit, $offset, $flavor, $max_version));
  }

  public function getUserProjects(string $user_id, int $limit, int $offset, string $flavor, string $max_version): array
  {
    return $this->project_manager->filterNotSafeForMinors($this->project_manager->getUserProjects($user_id, $limit, $offset, $flavor, $max_version));
  }

  /**
   * @return array<Project>
   */
  public function getProjectsKeyset(string $category, string $max_version, int $limit, string $flavor, ?\DateTimeInterface $cursor_date = null, ?int $cursor_value = null, ?string $cursor_id = null, ?User $user = null, ?string $tag = null, ?string $extension = null): array
  {
    if ('following' === $category) {
      $user_id = $user instanceof User ? $user->getId() : null;
      if (null === $user_id) {
        return [];
      }

      return $this->project_manager->filterNotSafeForMinors(
        $this->project_manager->getFollowingProjectsKeyset($user_id, $flavor, $max_version, $limit, $cursor_date, $cursor_id)
      );
    }

    $order_by = match ($category) {
      'most_viewed' => 'views',
      'most_downloaded' => 'downloads',
      default => 'uploaded_at',
    };

    return $this->project_manager->filterNotSafeForMinors(
      $this->project_manager->getProjectsKeyset($order_by, $flavor, $max_version, $limit, $cursor_date, $cursor_value, $cursor_id, $tag, $extension)
    );
  }

  /**
   * @return array{projects: list<Project>, liked_at: array<string, \DateTimeInterface>}
   */
  public function getLikedProjectsKeyset(?User $user, string $max_version, int $limit, string $flavor, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null, ?string $tag = null, ?string $extension = null): array
  {
    $user_id = $user?->getId();
    if (null === $user_id) {
      return ['projects' => [], 'liked_at' => []];
    }

    return $this->project_manager->getLikedProjectsKeyset($user_id, $flavor, $max_version, $limit, $cursor_date, $cursor_id, $tag, $extension);
  }

  /**
   * @return array<Project>
   */
  public function getProjectsUsingBrickKeyset(string $brick_type, int $limit, ?int $cursor_downloads = null, ?string $cursor_id = null): array
  {
    return $this->project_manager->getProjectsUsingBrickKeyset($brick_type, $limit, $cursor_downloads, $cursor_id);
  }

  /**
   * @return array<Project>
   */
  public function getFeaturedProjectsKeyset(?string $flavor, int $limit, string $platform, string $max_version, ?int $cursor_priority = null, ?int $cursor_id = null): array
  {
    $featured = $this->featured_repository->getFeaturedProgramsKeyset($flavor, $limit, $platform, $max_version, $cursor_priority, $cursor_id, $this->project_manager->getCurrentMinorId());

    return array_values(array_filter(
      $featured,
      function (FeaturedProject $featured): bool {
        $project = $featured->getProject();

        return !$project instanceof Project || !$this->project_manager->isHiddenFromCurrentMinor($project);
      }
    ));
  }

  /**
   * @return array<Project>
   */
  public function getUserProjectsKeyset(string $user_id, int $limit, string $flavor, string $max_version, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null): array
  {
    return $this->project_manager->getUserProjectsKeyset(
      $user_id, $flavor, $max_version, $limit, $cursor_date, $cursor_id, $this->project_manager->hidesNotForKidsOf($user_id)
    );
  }

  /**
   * @return array<Project>
   */
  public function getUserPublicProjectsKeyset(string $user_id, int $limit, string $flavor, string $max_version, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null): array
  {
    return $this->project_manager->getPublicUserProjectsKeyset(
      $user_id, $flavor, $max_version, $limit, $cursor_date, $cursor_id, $this->project_manager->hidesNotForKidsOf($user_id)
    );
  }

  /**
   * @return array<Project>
   */
  public function getRecommendedProjectsKeyset(string $project_id, string $category, string $max_version, int $limit, string $flavor, ?\DateTimeInterface $cursor_date = null, ?string $cursor_id = null): array
  {
    if ('similar' === $category) {
      return $this->getSimilarProjectsKeyset($project_id, $max_version, $limit, $flavor)['projects'];
    }

    if ('more_from_user' !== $category) {
      return [];
    }

    $source = $this->resolveBaseRecommendationSource($project_id);
    if (null === $source || null === $source['owner_id']) {
      return [];
    }

    return $this->project_manager->filterNotSafeForMinors(
      $this->project_manager->getMoreProjectsFromUserKeyset(
        $source['owner_id'], $project_id, $flavor, $max_version, $limit, $cursor_date, $cursor_id
      )
    );
  }

  /**
   * @return array{projects: list<Project>, scores: array<string, int>}
   */
  public function getSimilarProjectsKeyset(
    string $project_id,
    string $max_version,
    int $limit,
    string $flavor,
    ?int $cursor_score = null,
    ?int $cursor_downloads = null,
    ?string $cursor_id = null,
  ): array {
    $source = $this->resolveBaseRecommendationSource($project_id);
    if (null === $source) {
      return ['projects' => [], 'scores' => []];
    }

    $excluded = $source['source_id'] !== $project_id ? [$project_id] : [];

    return $this->project_manager->getSimilarProjectsKeyset(
      $source['source_id'],
      $source['owner_id'],
      $flavor,
      $max_version,
      $limit,
      $cursor_score,
      $cursor_downloads,
      $cursor_id,
      $excluded,
    );
  }

  public function getClientIp(): ?string
  {
    return $this->request_stack->getCurrentRequest()?->getClientIp();
  }

  public function getProjectExtensions(): array
  {
    return $this->extension_repository->getActiveExtensions();
  }

  public function getProjectTags(): array
  {
    return $this->tag_repository->getActiveTags();
  }

  /**
   * @throws FileNotFoundException when the project's files are gone (neither a ZIP nor an extracted directory)
   */
  public function getProjectCatrobatZipFile(string $id): ?File
  {
    $extracted_dir = $this->extracted_file_repository->getBaseDir($id);
    if (!$this->file_repository->checkIfProjectZipFileExists($id) && !is_dir($extracted_dir)) {
      $this->logger->warning('Project files missing, cannot provide .catrobat download', ['project_id' => $id]);

      throw new FileNotFoundException($extracted_dir);
    }

    try {
      if (!$this->file_repository->checkIfProjectZipFileExists($id)) {
        // Try reconstructing from content-addressable store first
        $reconstructed = $this->zip_reconstructor->reconstruct($id);
        if (null === $reconstructed) {
          $lock = $this->locks->createLock(ProjectZipReconstructor::lockName($id));
          $lock->acquire(true);
          try {
            if (!$this->file_repository->checkIfProjectZipFileExists($id)) {
              $code_xml = $extracted_dir.'/code.xml';
              if (!is_file($code_xml) || 0 === (int) filesize($code_xml)) {
                $this->logger->warning('Project code.xml missing, cannot provide .catrobat download', ['project_id' => $id]);

                return null;
              }

              // Fall back to existing behavior: zip from extracted files
              $this->file_repository->zipProject($extracted_dir, $id);
            }
          } finally {
            $lock->release();
          }
        }
      }

      $zipFile = $this->file_repository->getProjectZipFile($id);
      if (!$zipFile->isFile()) {
        return null;
      }
    } catch (\Throwable $e) {
      $this->logger->error('Can\'t get project zip', ['project_id' => $id, 'exception' => $e]);

      return null;
    }

    return $zipFile;
  }

  public function getCodeStatistics(Project $project): ?ProjectCodeStatistics
  {
    return $this->code_statistics_service->getStatistics($project);
  }

  /**
   * @return array{source_id: string, owner_id: ?string}|null
   */
  private function resolveBaseRecommendationSource(string $project_id): ?array
  {
    $project = $this->findProjectByID($project_id, true);
    if (null === $project) {
      return null;
    }

    $base_project = $project->isExample() ? $project->getProject() : $project;
    if (!$base_project instanceof Project) {
      return null;
    }

    return [
      'source_id' => $base_project->getId() ?? $project_id,
      'owner_id' => $base_project->getUser()?->getId(),
    ];
  }

  private function resolveProjectOwnerId(string $project_id): ?string
  {
    return $this->resolveBaseRecommendationSource($project_id)['owner_id'] ?? null;
  }
}
